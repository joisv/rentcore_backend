<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\CashDrawerShift;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\PricingTier;
use App\Models\ReturnInspection;
use App\Models\User;
use App\Services\ShiftEnforcementService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnService
{
    public function __construct(
        protected LateFeeCalculatorService $lateFeeCalculator
    ) {}

    /**
     * Process return inspection, enforce account guard, compute cascading late fees & waivers.
     */
    public function processReturn(Booking $booking, array $data, User $inspector): ReturnInspection
    {
        return DB::transaction(function () use ($booking, $data, $inspector) {
            // Lock the booking so a double-tap cannot create two inspections / refunds.
            $booking = Booking::withoutGlobalScopes()
                ->with(['items.asset.model.category', 'items.assetModel', 'addonItems'])
                ->lockForUpdate()
                ->findOrFail($booking->id);

            // Idempotent retry: a booking already returned exposes its existing inspection.
            if ($booking->status === 'returned') {
                $existingInspection = ReturnInspection::where('booking_id', $booking->id)->first();
                if ($existingInspection) {
                    return $existingInspection->load(['inspector', 'booking']);
                }
                throw ValidationException::withMessages([
                    'booking' => ["Booking {$booking->booking_code} tidak dalam status sewa aktif (status saat ini: {$booking->status})."],
                ]);
            }

            if ($booking->status !== 'rented') {
                throw ValidationException::withMessages([
                    'booking' => ["Booking {$booking->booking_code} tidak dalam status sewa aktif (status saat ini: {$booking->status})."],
                ]);
            }

            $booking->loadMissing(['items.asset.model.category', 'items.assetModel', 'addonItems']);

            // Enforce add-on return completeness when booking includes attached add-ons
            $activeAddonItems = $booking->items->filter(function ($item) {
                $isActive = $item->status === 'active' || $item->status === null;
                $isAddon = $item->item_type === 'addon'
                    || (bool) ($item->asset?->model?->is_addon ?? $item->assetModel?->is_addon ?? false);
                return $isActive && $isAddon;
            })->values();

            if ($activeAddonItems->isNotEmpty()) {
                $hasExplicitFlag = array_key_exists('addons_returned', $data);
                $addonsReturnedFlag = filter_var($data['addons_returned'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $returnedAddonIds = array_values(array_unique(array_map(
                    'intval',
                    (array) ($data['returned_addon_ids'] ?? [])
                )));
                $requiredAddonIds = $activeAddonItems->pluck('id')->map(fn ($id) => (int) $id)->all();
                $allIdsConfirmed = !empty($returnedAddonIds)
                    && empty(array_diff($requiredAddonIds, $returnedAddonIds));

                $validAddonsConfirmation = !empty($returnedAddonIds)
                    ? ($allIdsConfirmed && (!$hasExplicitFlag || $addonsReturnedFlag))
                    : $addonsReturnedFlag;

                if (!$validAddonsConfirmation) {
                    throw ValidationException::withMessages([
                        'addons_returned' => ['Pastikan seluruh add-on yang disewa telah dikembalikan dengan lengkap.'],
                    ]);
                }
            }

            // 1. Mandatory Critical Security Guard: Category-Aware Device Validation
            // Strictly scope validation by device ecosystem:
            // - iPhone / Apple devices: ONLY check Apple ID / iCloud Activation Lock. Strictly bypass Google/FRP.
            // - Android devices: Check Google FRP only if device is explicitly Android (operating_system == 'android' or category == 'android').
            // - Non-phone units (PlayStation, drones, powerbanks, tents, cameras): Bypass both completely.
            $requiresICloud = false;
            $requiresAndroidFrp = false;

            $checklist = $data['checklist_results'] ?? [];
            $platformHint = strtolower((string)($checklist['device_platform'] ?? ''));

            if ($booking->items->isNotEmpty()) {
                foreach ($booking->items as $item) {
                    $model = $item->asset?->model;
                    if (!$model) {
                        continue;
                    }
                    if ($item->item_type === 'addon' || $model->isAddon()) {
                        continue;
                    }

                    $category = $model->category;
                    $catSlug = trim(strtolower((string)($category?->slug ?? '')));
                    $catName = trim(strtolower((string)($category?->name ?? '')));
                    $brand = strtolower((string)($model->brand ?? ''));
                    $modelName = strtolower((string)($model->name ?? ''));
                    $assetCode = strtolower((string)($item->asset?->asset_code ?? ''));
                    $os = strtolower((string)($model->specifications['operating_system'] ?? $model->specifications['os'] ?? ''));

                    // A. Non-phone explicit exclusions (PlayStation, drones, powerbanks, outdoor gear/tents, cameras, audio, projectors)
                    $isNonPhoneCategory = (
                        str_contains($catSlug, 'konsol') || str_contains($catName, 'konsol') ||
                        str_contains($catSlug, 'console') || str_contains($catName, 'console') ||
                        str_contains($catSlug, 'game') || str_contains($catName, 'game') ||
                        str_contains($catSlug, 'kamera') || str_contains($catName, 'kamera') ||
                        str_contains($catSlug, 'camera') || str_contains($catName, 'camera') ||
                        str_contains($catSlug, 'proyektor') || str_contains($catName, 'proyektor') ||
                        str_contains($catSlug, 'projector') || str_contains($catName, 'projector') ||
                        str_contains($catSlug, 'outdoor') || str_contains($catName, 'outdoor') ||
                        str_contains($catSlug, 'tenda') || str_contains($catName, 'tenda') ||
                        str_contains($catSlug, 'camp') || str_contains($catName, 'camp') ||
                        str_contains($catSlug, 'drone') || str_contains($catName, 'drone') ||
                        str_contains($catSlug, 'powerbank') || str_contains($catName, 'powerbank') ||
                        str_contains($catSlug, 'audio') || str_contains($catName, 'audio') ||
                        str_contains($catSlug, 'lensa') || str_contains($catName, 'lensa') ||
                        str_contains($catSlug, 'kendaraan') || str_contains($catName, 'kendaraan') ||
                        str_contains($catSlug, 'vehicle') || str_contains($catName, 'vehicle')
                    );

                    $isNonPhoneModel = (
                        str_contains($modelName, 'playstation') || str_contains($modelName, 'ps4') || str_contains($modelName, 'ps5') ||
                        str_contains($modelName, 'nintendo') || str_contains($modelName, 'xbox') ||
                        str_contains($modelName, 'alpha') || str_contains($modelName, 'dslr') || str_contains($modelName, 'mirrorless') ||
                        str_contains($modelName, 'lumens') || str_contains($modelName, 'projector') || str_contains($modelName, 'proyektor') ||
                        str_contains($modelName, 'tenda') || str_contains($modelName, 'tent') || str_contains($modelName, 'carrier') ||
                        str_contains($modelName, 'drone') || str_contains($modelName, 'mavic') ||
                        str_contains($modelName, 'powerbank')
                    );

                    if ($isNonPhoneCategory || $isNonPhoneModel) {
                        continue;
                    }

                    // B. Apple / iPhone device check
                    // If device is Apple / iPhone / iOS hardware:
                    $isAppleDevice = (
                        $platformHint === 'ios' ||
                        str_contains($brand, 'apple') ||
                        str_contains($catSlug, 'apple') || str_contains($catName, 'apple') ||
                        str_contains($catSlug, 'iphone') || str_contains($catName, 'iphone') ||
                        str_contains($catSlug, 'ipad') || str_contains($catName, 'ipad') ||
                        str_contains($catSlug, 'ios') || str_contains($catName, 'ios') ||
                        str_contains($modelName, 'iphone') || str_contains($modelName, 'ipad') ||
                        str_contains($modelName, 'macbook') ||
                        str_starts_with($assetCode, 'iph') || str_starts_with($assetCode, 'app') ||
                        $os === 'ios'
                    );

                    if ($isAppleDevice) {
                        $requiresICloud = true;
                        // An Apple device NEVER requires Android Google FRP!
                        $requiresAndroidFrp = false;
                        break;
                    }

                    // C. Android / non-Apple smartphone check: Strictly triggers ONLY for smartphone categories / Android OS / FRP-flagged phones (never for Apple or non-phone hardware)
                    $isSmartphoneCategory = (bool)preg_match('/\b(smartphone|smartphones|handphone|handphones|hp|phone|phones|mobile|mobiles)\b/i', $catSlug)
                        || (bool)preg_match('/\b(smartphone|smartphones|handphone|handphones|hp|phone|phones|mobile|mobiles)\b/i', $catName);
                    $isAndroidBrand = in_array($brand, ['samsung', 'google', 'xiaomi', 'oppo', 'vivo', 'realme', 'infinix', 'poco', 'asus']);
                    $isAndroidPhone = $isAndroidBrand || (bool)preg_match('/(galaxy|pixel|redmi|poco|realme|infinix)/i', $modelName);
                    $isAndroidCat = str_contains($catSlug, 'android') || str_contains($catName, 'android');
                    $isAndroidOs = $os === 'android' || $platformHint === 'android';

                    if (!$isAppleDevice && ($isSmartphoneCategory || $isAndroidCat || $isAndroidOs || ($isAndroidPhone && $model->requires_frp_check))) {
                        $requiresAndroidFrp = true;
                    }
                }
            }

            // CRITICAL INVARIANT: If this booking involves Apple/iPhone hardware, Google FRP is strictly bypassed!
            if ($requiresICloud || $platformHint === 'ios') {
                $requiresAndroidFrp = false;
            }

            $isQuarantined = !empty($checklist['account_quarantined']) || ($checklist['account_status'] ?? '') === 'quarantined';
            $isAccountClearedFlag = !empty($checklist['frp_cleared'])
                || !empty($checklist['account_removed'])
                || !empty($data['frp_cleared'])
                || !empty($data['account_removed']);

            if ($requiresICloud) {
                // Strictly Apple ID / iCloud validation
                if (empty($checklist['icloud_removed']) && !$isAccountClearedFlag && !$isQuarantined) {
                    throw ValidationException::withMessages([
                        'checklist' => ['Akun iCloud / Apple ID wajib dipastikan telah dikeluarkan (Sign Out) sebelum pengembalian dapat diproses, atau tandai sebagai Karantina Akun jika memerlukan tindak lanjut khusus.'],
                    ]);
                }

                if ($isQuarantined && empty($data['staff_notes']) && empty($checklist['quarantine_notes'])) {
                    throw ValidationException::withMessages([
                        'staff_notes' => ['Catatan staf wajib diisi untuk mendokumentasikan alasan karantina akun dan rencana tindak lanjut.'],
                    ]);
                }
            } elseif ($requiresAndroidFrp) {
                // Strictly Smartphone Google / FRP account validation
                $isFrpRemoved = !empty($checklist['frp_removed'])
                    || !empty($checklist['google_account_removed'])
                    || $isAccountClearedFlag;
                if (!$isFrpRemoved && !$isQuarantined) {
                    throw ValidationException::withMessages([
                        'checklist' => ['Pastikan akun perangkat (iCloud / Google / FRP) telah dikeluarkan sebelum menyelesaikan pengembalian.'],
                    ]);
                }

                if ($isQuarantined && empty($data['staff_notes']) && empty($checklist['quarantine_notes'])) {
                    throw ValidationException::withMessages([
                        'staff_notes' => ['Catatan staf wajib diisi untuk mendokumentasikan alasan karantina akun dan rencana tindak lanjut.'],
                    ]);
                }
            }

            $business = \App\Models\Business::find($booking->business_id);
            $businessTz = $business?->timezone ?: 'Asia/Jakarta';

            if (!empty($data['returned_at'])) {
                $rawReturnedAt = (string)$data['returned_at'];
                if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $rawReturnedAt)) {
                    $returnedAt = Carbon::parse($rawReturnedAt)->setTimezone('UTC');
                } else {
                    $returnedAt = Carbon::parse($rawReturnedAt, $businessTz)->setTimezone('UTC');
                }
            } else {
                $returnedAt = Carbon::now('UTC');
            }

            // 2. Centralized Late Fee Policy Engine (4-step formula + waiver governance)
            $feeCalc = $this->lateFeeCalculator->calculate($booking, $returnedAt);
            $lateMinutes = (int) $feeCalc['raw_overdue_minutes'];
            $calculatedLateFee = (float) $feeCalc['calculated_fee'];
            $waivedLateFee = 0.00;
            $waiveReason = trim((string) (
                $data['late_fee_waiver_reason']
                ?? $data['late_fee_waive_reason']
                ?? ''
            )) ?: null;
            $lateFee = $calculatedLateFee;

            $requestedDiscount = null;
            if (array_key_exists('late_fee_discount', $data) && $data['late_fee_discount'] !== null && is_numeric($data['late_fee_discount'])) {
                $requestedDiscount = max(0.0, (float) $data['late_fee_discount']);
            } elseif (array_key_exists('waived_late_fee', $data) && $data['waived_late_fee'] !== null && is_numeric($data['waived_late_fee'])) {
                $requestedDiscount = max(0.0, (float) $data['waived_late_fee']);
            }

            $requestedFinalFee = null;
            if (array_key_exists('final_late_fee', $data) && $data['final_late_fee'] !== null && is_numeric($data['final_late_fee'])) {
                $requestedFinalFee = round(max(0.0, (float) $data['final_late_fee']), 2);
            }

            $damageFee = (float) ($data['damage_fee'] ?? 0.00);
            $hasExplicitDiscount = $requestedDiscount !== null && $requestedDiscount > 0.009;
            $hasExplicitFinalReduction = $requestedFinalFee !== null && $requestedFinalFee < ($calculatedLateFee - 0.01);
            $clientReducedWithReason = isset($data['late_fee'])
                && is_numeric($data['late_fee'])
                && (float) $data['late_fee'] < ($calculatedLateFee - 0.01)
                && $waiveReason !== null;

            $isWaivingOrReducing = ($hasExplicitDiscount || $hasExplicitFinalReduction || $clientReducedWithReason)
                && $calculatedLateFee > 0;

            if ($isWaivingOrReducing) {
                // Role Guard: If cashier waiver is disabled by store policy, only Owner may waive/reduce
                $allowCashierWaiver = $business ? (bool) ($business->allow_cashier_late_fee_waiver ?? true) : true;
                if (!$allowCashierWaiver) {
                    $member = $business ? $inspector->getBusinessMembership($business->id) : null;
                    $isOwner = ($member && $member->isOwner())
                        || ($business && (string) $business->owner_id === (string) $inspector->id)
                        || $inspector->isSuperAdmin()
                        || $inspector->isPlatformAdmin();
                    if (!$isOwner) {
                        throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                            403,
                            'Hanya Owner yang diizinkan menyesuaikan atau membebaskan denda keterlambatan.'
                        );
                    }
                }

                // Mandatory Reason Guard (422)
                if ($waiveReason === null) {
                    throw ValidationException::withMessages([
                        'late_fee_waiver_reason' => ['Alasan keringanan atau pembebasan denda keterlambatan wajib diisi.'],
                        'late_fee_waive_reason' => ['Alasan keringanan atau pembebasan denda keterlambatan wajib diisi.'],
                    ]);
                }

                if ($hasExplicitFinalReduction) {
                    $lateFee = $requestedFinalFee;
                    $waivedLateFee = round(max(0.0, $calculatedLateFee - $lateFee), 2);
                } elseif ($hasExplicitDiscount) {
                    $waivedLateFee = round(min($calculatedLateFee, $requestedDiscount), 2);
                    $lateFee = round(max(0.0, $calculatedLateFee - $waivedLateFee), 2);
                } elseif ($clientReducedWithReason) {
                    $lateFee = round(max(0.0, (float) $data['late_fee']), 2);
                    $waivedLateFee = round(max(0.0, $calculatedLateFee - $lateFee), 2);
                }
            }

            // Server-side Penalty Authority: require valid Manager PIN if damage_fee > 0
            // or if client late_fee deviates arbitrarily without an explicit waiver discount + reason.
            $clientLateFeeDeviates = !$isWaivingOrReducing
                && isset($data['late_fee'])
                && is_numeric($data['late_fee'])
                && abs((float) $data['late_fee'] - $lateFee) > 0.01;

            if ($damageFee > 0 || $clientLateFeeDeviates) {
                ManagerPinVerificationService::verify(
                    $inspector,
                    $data['manager_pin'] ?? null,
                    $booking->business_id ? (int) $booking->business_id : null,
                    (int) ($booking->affiliate_id ?? $booking->branch_id ?? $inspector->affiliate_id),
                    $damageFee > 0
                        ? 'Pengenaan biaya kerusakan unit memerlukan otorisasi PIN Manager.'
                        : 'Perubahan nominal denda keterlambatan dari hitungan sistem memerlukan otorisasi PIN Manager.',
                    request()?->ip(),
                    'ReturnInspection'
                );

                if ($clientLateFeeDeviates) {
                    $lateFee = round(max(0.00, (float) $data['late_fee']), 2);
                    if ($lateFee < $calculatedLateFee) {
                        $waivedLateFee = round($calculatedLateFee - $lateFee, 2);
                    }
                }
            }

            $totalPenalty = round($lateFee + $damageFee, 2);
            $collectedDeposit = (float) $booking->payments()
                ->where('type', 'deposit')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'void');
                })
                ->sum('amount');
            $refundableDepositPool = min($collectedDeposit, (float) $booking->deposit_fee);
            $depositOffset = round(min($refundableDepositPool, $totalPenalty), 2);
            $depositRefunded = max(0.0, round($refundableDepositPool - $depositOffset, 2));
            $uncoveredPenalty = max(0.0, round($totalPenalty - $depositOffset, 2));

            // Pre-validate Cash Shift & Cash Tender if uncovered penalty is being paid immediately or refund is owed
            $paymentMethod = null;
            $isCash = false;
            $activeShift = null;
            $branchId = (int)($booking->affiliate_id ?? $booking->branch_id ?? $inspector->affiliate_id);

            if ($depositRefunded > 0) {
                $activeShift = ShiftEnforcementService::requireActiveShift(
                    $branchId,
                    $inspector,
                    true,
                    'mengeluarkan uang titipan jaminan sewa (deposit refund) dari laci kasir'
                );
            }

            $hasPenaltyMethodSpec = !empty($data['penalty_payment_method_id'])
                || !empty($data['payment_method'])
                || !empty($data['payment_channel']);

            if ($uncoveredPenalty > 0 && $hasPenaltyMethodSpec) {
                $paymentMethod = PaymentMethod::resolveFromInput(
                    $data['penalty_payment_method_id'] ?? null,
                    $data['payment_method'] ?? null,
                    $data['payment_channel'] ?? null
                );
                if (!$paymentMethod) {
                    throw ValidationException::withMessages([
                        'penalty_payment_method_id' => ['Metode pembayaran tidak valid atau tidak ditemukan.'],
                    ]);
                }
                $isCash = strtoupper($paymentMethod->code) === 'CASH' || stripos($paymentMethod->name, 'tunai') !== false;

                // Enforce business & branch payment method availability
                $business = \App\Models\Business::find($booking->business_id);
                if ($business && !$business->isPaymentMethodEnabled($paymentMethod, $branchId)) {
                    throw ValidationException::withMessages([
                        'penalty_payment_method_id' => ["Metode pembayaran {$paymentMethod->name} sedang dinonaktifkan oleh pemilik usaha."],
                    ]);
                }

                // Cash Shift Guard: Enforce active shift before accepting penalty payment
                $activeShift = ShiftEnforcementService::requireActiveShift(
                    $branchId,
                    $inspector,
                    $isCash,
                    'menerima pembayaran denda pengembalian unit di kasir'
                );

                if ($isCash && isset($data['cash_received']) && (float)$data['cash_received'] < $uncoveredPenalty) {
                    throw ValidationException::withMessages([
                        'cash_received' => [
                            'Jumlah uang tunai yang diterima (Rp ' . number_format((float)$data['cash_received'], 0, ',', '.') . 
                            ') kurang dari total tagihan denda (Rp ' . number_format($uncoveredPenalty, 0, ',', '.') . ').'
                        ],
                    ]);
                }
            }

            // 3. Create ReturnInspection Record
            $conditionGrade = $data['condition_grade'] ?? 'A';
            try {
                $returnInspection = ReturnInspection::create([
                    'booking_id' => $booking->id,
                    'inspected_by' => $inspector->id,
                    'returned_at' => $returnedAt,
                    'condition_grade' => $conditionGrade,
                    'battery_health_final' => $data['battery_health_final'] ?? null,
                    'checklist_results' => $checklist,
                    'accessories_returned' => $data['accessories_returned'] ?? ['cable' => true, 'adapter' => true],
                    'late_minutes' => $lateMinutes,
                    'late_fee' => $lateFee,
                    'calculated_late_fee' => $calculatedLateFee,
                    'waived_late_fee' => $waivedLateFee,
                    'final_late_fee' => $lateFee,
                    'late_fee_waive_reason' => $waiveReason,
                    'damage_fee' => $damageFee,
                    'total_penalty' => $totalPenalty,
                    'deposit_refunded' => $depositRefunded,
                    'staff_notes' => $data['staff_notes'] ?? null,
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                $existingInspection = ReturnInspection::where('booking_id', $booking->id)->first();
                if (!$existingInspection) {
                    throw $e;
                }
                return $existingInspection->load(['inspector', 'booking']);
            }

            // 4. Update Booking Status
            $newPaymentStatus = $booking->payment_status;
            if ($uncoveredPenalty > 0 && !$hasPenaltyMethodSpec) {
                $newPaymentStatus = 'partial';
            }

            $booking->update([
                'status' => 'returned',
                'payment_status' => $newPaymentStatus,
            ]);

            // 5. Update Asset Status for active items only (ready if grade A/B without damage, maintenance if damaged or account quarantined)
            // Exchanged units in maintenance must remain in maintenance!
            $newAssetStatus = ($damageFee > 0 || $conditionGrade === 'C' || $isQuarantined) ? 'maintenance' : 'ready';
            $itemsToReturn = $booking->items->filter(fn ($it) => $it->status === 'active' || $it->status === null);
            if ($itemsToReturn->isEmpty()) {
                $itemsToReturn = $booking->items;
            }

            foreach ($itemsToReturn as $item) {
                if ($item->asset) {
                    $item->asset->update([
                        'status' => $newAssetStatus,
                        'condition_grade' => $conditionGrade,
                        'battery_health' => $data['battery_health_final'] ?? $item->asset->battery_health,
                    ]);
                }
                $item->update([
                    'status' => 'returned',
                    'is_returned' => true,
                    'returned_at' => $returnedAt,
                ]);
            }

            // 6. Record Penalty Payment for uncovered remainder only (never double-charge deposit offset)
            if ($uncoveredPenalty > 0 && $paymentMethod !== null) {
                $existingPenaltyTx = PaymentTransaction::where('booking_id', $booking->id)
                    ->where('type', 'penalty')
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', '!=', 'void');
                    })
                    ->first();

                if (!$existingPenaltyTx) {
                    $amountToPay = $uncoveredPenalty;
                    $cashReceived = $isCash ? (float)($data['cash_received'] ?? $amountToPay) : $amountToPay;
                    $cashChange = $isCash ? max(0, $cashReceived - $amountToPay) : 0.00;

                    $datePrefix = TimezoneService::businessDatePrefix($business);
                    $randomSuffix = strtoupper(substr(uniqid(), -4));
                    $txCode = sprintf('TX-PEN-%s-%s-%s', $datePrefix, strtoupper(substr((string) \Illuminate\Support\Str::ulid(), -8)), $randomSuffix);
                    $receiptNumber = sprintf('REC-PEN-%s-%s-%s', $booking->affiliate->code ?? 'CTR', $datePrefix, $randomSuffix);

                    $idempotencyKey = $data['idempotency_key'] ?? null;
                    try {
                        PaymentTransaction::create([
                            'business_id' => $booking->business_id ?? app(\App\Tenancy\TenantContext::class)->getBusinessId(),
                            'branch_id' => $booking->affiliate_id ?? $inspector->affiliate_id,
                            'shift_id' => $activeShift?->id,
                            'transaction_code' => $txCode,
                            'receipt_number' => $receiptNumber,
                            'idempotency_key' => $idempotencyKey,
                            'booking_id' => $booking->id,
                            'payment_method_id' => $paymentMethod->id,
                            'processed_by' => $inspector->id,
                            'type' => 'penalty',
                            'status' => 'completed',
                            'direction' => 'inflow',
                            'amount' => $amountToPay,
                            'cash_received' => $cashReceived,
                            'cash_change' => $cashChange,
                            'notes' => !empty($data['staff_notes']) ? $data['staff_notes'] : 'Pembayaran denda keterlambatan/kerusakan unit',
                            'transacted_at' => Carbon::now(),
                        ]);
                    } catch (\Illuminate\Database\UniqueConstraintViolationException | \Illuminate\Database\QueryException $e) {
                        if (!$idempotencyKey || !PaymentTransaction::where('idempotency_key', $idempotencyKey)->exists()) {
                            throw $e;
                        }
                    }

                    $isRentalSettled = $booking->netPaidAmount() >= (float) $booking->total_bill;

                    $booking->update([
                        'payment_status' => $isRentalSettled ? 'paid' : 'partial',
                    ]);
                }
            }

            // 6b. Record Deposit Refund distinctly (`type = 'deposit_refund'`) so it is tracked in cash drawer outflow without distorting net daily revenue
            if ($depositRefunded > 0) {
                $existingRefundTx = PaymentTransaction::where('booking_id', $booking->id)
                    ->where('type', 'deposit_refund')
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', '!=', 'void');
                    })
                    ->first();

                if (!$existingRefundTx) {
                    $cashMethod = PaymentMethod::where('code', 'CASH')->orWhere('code', 'cash')->first()
                        ?? PaymentMethod::first();

                    $datePrefix = TimezoneService::businessDatePrefix($business);
                    $randomSuffix = strtoupper(substr(uniqid(), -4));
                    $txCode = sprintf('TX-DEPREF-%s-%s-%s', $datePrefix, strtoupper(substr((string) \Illuminate\Support\Str::ulid(), -8)), $randomSuffix);
                    $receiptNumber = sprintf('REC-DEPREF-%s-%s-%s', $booking->affiliate->code ?? 'CTR', $datePrefix, $randomSuffix);

                    PaymentTransaction::create([
                        'business_id' => $booking->business_id ?? app(\App\Tenancy\TenantContext::class)->getBusinessId(),
                        'branch_id' => $booking->affiliate_id ?? $inspector->affiliate_id,
                        'shift_id' => $activeShift?->id,
                        'transaction_code' => $txCode,
                        'receipt_number' => $receiptNumber,
                        'booking_id' => $booking->id,
                        'payment_method_id' => $cashMethod ? $cashMethod->id : 1,
                        'processed_by' => $inspector->id,
                        'type' => 'deposit_refund',
                        'status' => 'completed',
                        'direction' => 'outflow',
                        'amount' => $depositRefunded,
                        'cash_received' => $depositRefunded,
                        'cash_change' => 0.00,
                        'notes' => 'Pengembalian uang titipan jaminan sewa (deposit refund) saat pengembalian unit',
                        'transacted_at' => Carbon::now(),
                    ]);
                }
            }

            // 7. Immutable Security Audit Logging
            AuditLogService::log(
                $inspector,
                'booking.returned',
                'ReturnInspection',
                $returnInspection->id,
                [
                    'booking_code' => $booking->booking_code,
                    'condition_grade' => $conditionGrade,
                    'battery_health_final' => $returnInspection->battery_health_final,
                    'late_minutes' => $lateMinutes,
                    'grace_period_minutes' => $feeCalc['grace_minutes'],
                    'grace_mode' => $feeCalc['grace_mode'],
                    'billable_minutes' => $feeCalc['billable_minutes'],
                    'billed_units' => $feeCalc['billed_units'],
                    'unit_label' => $feeCalc['unit_label'],
                    'billable_hours' => $feeCalc['billable_hours'],
                    'hourly_late_rate' => $feeCalc['applied_rate'],
                    'rate_source' => $feeCalc['rate_source'],
                    'rounding_mode' => $feeCalc['rounding_mode'],
                    'daily_rate_cap' => $feeCalc['daily_rate_cap'],
                    'was_capped' => $feeCalc['cap_applied'],
                    'calculated_late_fee' => $calculatedLateFee,
                    'waived_late_fee' => $waivedLateFee,
                    'final_late_fee' => $lateFee,
                    'late_fee' => $lateFee,
                    'late_fee_waive_reason' => $waiveReason,
                    'late_fee_waiver_reason' => $waiveReason,
                    'damage_fee' => $damageFee,
                    'total_penalty' => $totalPenalty,
                    'icloud_removed' => $requiresICloud ? !$isQuarantined : ($requiresAndroidFrp ? !$isQuarantined : null),
                    'frp_cleared' => ($requiresICloud || $requiresAndroidFrp) ? !$isQuarantined : null,
                    'addons_returned' => $activeAddonItems->isNotEmpty() ? true : null,
                ],
                [
                    'previous_status' => 'rented',
                ],
                request()?->ip(),
                $booking->affiliate_id
            );

            return $returnInspection->load('booking.items.asset.model', 'booking.payments.paymentMethod', 'inspector');
        });
    }
}
