<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Services\AuditLogService;
use App\Services\IdempotencyService;
use App\Services\ManagerPinVerificationService;
use App\Services\ShiftEnforcementService;
use App\Services\TimezoneService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashierController extends Controller
{
    /**
     * Get active payment methods filtered by business and branch configuration.
     */
    public function paymentMethods(Request $request): JsonResponse
    {
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();
        $user = $request->user();

        $branchId = null;
        if ($request->has('branch_id')) {
            $rawBranch = $request->get('branch_id');
            if ($rawBranch !== null && $rawBranch !== '' && $rawBranch !== 'null' && $rawBranch !== 'all') {
                $branchId = (int)$rawBranch;
            }
        } elseif ($request->header('X-Branch-Id')) {
            $headerBranch = trim((string)$request->header('X-Branch-Id'));
            if ($headerBranch !== '' && $headerBranch !== 'null' && $headerBranch !== 'all' && is_numeric($headerBranch)) {
                $branchId = (int)$headerBranch;
            }
        } elseif ($tenantContext->isBranchRestricted()) {
            $branchId = $tenantContext->getBranchId();
        } elseif (!$businessId && $user?->affiliate_id) {
            $branchId = (int)$user->affiliate_id;
        }

        if ($branchId !== null && $businessId) {
            $branchExists = \App\Models\Affiliate::withoutGlobalScopes()
                ->where('id', $branchId)
                ->where('business_id', $businessId)
                ->exists();
            if (!$branchExists || ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch($branchId))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Cabang tidak valid untuk bisnis rental ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        $cacheKey = $branchId ? "branch_{$branchId}_payment_methods" : "business_{$businessId}_payment_methods";

        $filteredMethods = Cache::remember($cacheKey, 3600, function () use ($businessId, $branchId) {
            PaymentMethod::ensureCoreMethodsExist();

            $business = $businessId ? \App\Models\Business::find($businessId) : null;
            if (!$business && $branchId) {
                $branch = \App\Models\Affiliate::find($branchId);
                $business = $branch?->business;
            }

            $allMethods = PaymentMethod::where('is_active', true)->get();

            if ($business) {
                $config = $business->getPaymentMethodsConfig($branchId ? (int)$branchId : null);
                $qrisImageUrl = $business->getQrisImageUrl($branchId ? (int)$branchId : null);

                return $allMethods->filter(function ($m) use ($business, $branchId) {
                    return $business->isPaymentMethodEnabled($m, $branchId ? (int)$branchId : null);
                })->map(function ($m) use ($qrisImageUrl, $config) {
                    $item = $m->toArray();
                    $item['name'] = $m->displayLabel();
                    if (strtoupper($m->code) === 'QRIS') {
                        $item['qris_image_url'] = $qrisImageUrl;
                        $item['qris_raw_payload'] = $config['qris_raw_payload'] ?? null;
                        $item['is_dynamic_qris_enabled'] = (bool)($config['is_dynamic_qris_enabled'] ?? false);
                    }
                    return $item;
                })->values()->all();
            }

            return $allMethods->map(function ($m) {
                $item = $m->toArray();
                $item['name'] = $m->displayLabel();
                return $item;
            })->values()->all();
        });

        return response()->json([
            'success' => true,
            'data' => $filteredMethods,
        ]);
    }

    /**
     * POS Cashier: Process payment for a rental transaction or penalty.
     * Enforces multi-tenant isolation, row locking against double payments,
     * authoritative amount due recalculation, cash change calculation,
     * and immutable financial ledger writing.
     */
    public function processPayment(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $request->validate([
            'booking_id' => 'required|integer',
            'payment_method_id' => 'required_without_all:payment_method,payment_channel|nullable|integer|exists:payment_methods,id',
            'payment_method' => 'nullable|string|max:50',
            'payment_channel' => 'nullable|string|max:50',
            'payment_type' => 'nullable|in:settlement,penalty,dp,extension',
            'amount' => 'nullable|numeric|gt:0',
            'cash_received' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
            'external_reference' => 'nullable|string|max:100',
            'frp_cleared' => 'nullable|boolean',
            'account_removed' => 'nullable|boolean',
            'is_handover_settlement' => 'nullable|boolean',
            'asset_unit_id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('assets', 'id')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'collateral_type' => 'nullable|string|max:100',
            'collateral_type_id' => 'nullable|string|max:64',
            'collateral_type_name' => 'nullable|string|max:100',
            'collateral_storage_slot' => 'nullable|string|max:100',
            'collateral_detail' => 'nullable|string|max:150',
            'collateral_deposit_amount' => 'nullable|numeric|min:0',
            'start_now' => 'nullable|boolean',
            'keep_original_end_at' => 'nullable|boolean',
        ]);

        if (!$businessId && (!$user || !$user->isSuperAdmin())) {
            return response()->json([
                'success' => false,
                'message' => 'Konteks bisnis tidak valid.',
            ], 403);
        }

        $bookingQuery = Booking::query()
            ->with(['customer', 'items.asset.model', 'payments.paymentMethod', 'returnInspection', 'affiliate']);

        if ($businessId) {
            $bookingQuery->where('business_id', $businessId);
        }

        $booking = $bookingQuery->findOrFail($request->booking_id);

        // Enforce multi-tenant & branch-level authorization
        if ($user && !$user->isSuperAdmin()) {
            $membership = $user->getBusinessMembership($booking->business_id);
            $allowedBranchIds = $user->getBranchIdsForBusiness($booking->business_id);

            if (!$membership && $user->affiliate_id && (int)$booking->affiliate_id !== (int)$user->affiliate_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk memproses pembayaran cabang lain.',
                ], 403);
            }

            if ($membership && !$membership->isOwner() && !empty($allowedBranchIds)
                && !in_array((int)$booking->affiliate_id, array_map('intval', $allowedBranchIds), true)
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk memproses pembayaran cabang lain.',
                ], 403);
            }
        }

        $type = $request->get('payment_type', 'settlement');
        $paymentMethod = PaymentMethod::resolveFromInput(
            $request->input('payment_method_id'),
            $request->input('payment_method'),
            $request->input('payment_channel')
        );
        if (!$paymentMethod) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Metode pembayaran tidak valid atau tidak ditemukan.'],
            ]);
        }
        $isCash = strtoupper($paymentMethod->code) === 'CASH';

        // Enforce business & branch payment method availability
        $business = \App\Models\Business::find($booking->business_id);
        if ($business && !$business->isPaymentMethodEnabled($paymentMethod, $booking->affiliate_id)) {
            throw ValidationException::withMessages([
                'payment_method_id' => ["Metode pembayaran {$paymentMethod->name} sedang dinonaktifkan oleh pemilik usaha."],
            ]);
        }

        $idempotencyKey = $request->header('X-Idempotency-Key') ?? $request->input('idempotency_key');
        $effectiveBizId = $businessId ?? $booking->business_id ?? $user?->business_id;

        return IdempotencyService::execute(
            $request,
            $effectiveBizId ? (int) $effectiveBizId : null,
            'cashier.pay',
            function () use ($booking, $paymentMethod, $isCash, $type, $request, $user, $idempotencyKey, $tenantContext): JsonResponse {
        if ($idempotencyKey) {
            $existingTx = PaymentTransaction::where('business_id', $booking->business_id ?? $user->business_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existingTx) {
                return response()->json([
                    'success' => true,
                    'message' => 'Pembayaran telah diproses sebelumnya (Idempotent).',
                    'data' => [
                        'transaction_id' => $existingTx->id,
                        'transaction_code' => $existingTx->transaction_code,
                        'receipt_number' => $existingTx->receipt_number,
                        'amount' => (float)$existingTx->amount,
                        'cash_received' => (float)$existingTx->cash_received,
                        'cash_change' => (float)$existingTx->cash_change,
                        'status' => $existingTx->status,
                        'payment' => $existingTx->load('paymentMethod'),
                        'is_idempotent' => true,
                    ],
                ])->header('X-Idempotent-Replay', 'true');
            }
        }

        $cashierBranchId = (int)($booking->affiliate_id ?? $tenantContext->getBranchId() ?? $user->affiliate_id);
        $activeShift = null;
        if ($request->filled('shift_id')) {
            $activeShift = \App\Models\CashDrawerShift::where('id', $request->shift_id)
                ->where('branch_id', $cashierBranchId)
                ->where('status', 'open')
                ->first();
        }
        $activeShift = $activeShift ?? ShiftEnforcementService::requireActiveShift(
            $cashierBranchId,
            $user,
            $isCash,
            'memproses transaksi'
        );

        try {
            return DB::transaction(function () use ($booking, $paymentMethod, $isCash, $type, $request, $user, $idempotencyKey, $cashierBranchId, $activeShift) {
            // Re-fetch booking with row-level pessimistic lock
            $lockedBooking = Booking::withoutGlobalScopes()
                ->with(['items.asset.model', 'items.assetModel', 'assetModel', 'assetUnit', 'affiliate', 'payments'])
                ->where('id', $booking->id)
                ->lockForUpdate()
                ->first();

            if (in_array($lockedBooking->status, ['cancelled', 'no_show', 'expired'], true)) {
                throw ValidationException::withMessages([
                    'booking' => ["Pembayaran tidak dapat diproses untuk booking berstatus '{$lockedBooking->status}'."],
                ]);
            }

            if (
                $request->boolean('is_handover_settlement') &&
                $request->boolean('start_now') &&
                in_array($lockedBooking->status, ['booked', 'reserved', 'confirmed', 'waiting_handover'], true)
            ) {
                $lockedBooking = app(\App\Services\BookingService::class)->applyEarlyPickupShift(
                    $lockedBooking,
                    $request->boolean('keep_original_end_at')
                );
            }

            if ($type === 'settlement' || $type === 'extension' || $type === 'dp') {
                $alreadyPaid = $lockedBooking->netPaidAmount();
                $remainingDue = max(0.0, round((float)$lockedBooking->total_bill - $alreadyPaid, 2));

                if ($remainingDue <= 0) {
                    throw ValidationException::withMessages([
                        'booking' => ['Transaksi sewa ini sudah lunas sebelumnya.'],
                    ]);
                }

                $amountToPay = $request->filled('amount') ? min((float)$request->amount, $remainingDue) : $remainingDue;
            } elseif ($type === 'penalty') {
                $inspection = $lockedBooking->returnInspection;
                if (!$inspection || (float)$inspection->total_penalty <= 0) {
                    throw ValidationException::withMessages([
                        'booking' => ['Tidak ada tagihan denda untuk transaksi ini.'],
                    ]);
                }
                $collectedDeposit = (float)$lockedBooking->payments()
                    ->where('type', 'deposit')
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', 'completed');
                    })
                    ->sum('amount');
                $depositOffset = round(min(min($collectedDeposit, (float)$lockedBooking->deposit_fee), (float)$inspection->total_penalty), 2);
                $netPenaltyDue = max(0.0, round((float)$inspection->total_penalty - $depositOffset, 2));

                $penaltyPaid = (float)$lockedBooking->payments()
                    ->where('type', 'penalty')
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', 'completed');
                    })
                    ->sum('amount');
                $remainingPenalty = max(0.0, round($netPenaltyDue - $penaltyPaid, 2));

                if ($remainingPenalty <= 0) {
                    throw ValidationException::withMessages([
                        'booking' => ['Denda untuk transaksi ini sudah lunas.'],
                    ]);
                }

                $amountToPay = $request->filled('amount') ? min((float)$request->amount, $remainingPenalty) : $remainingPenalty;
            } else {
                $amountToPay = (float)($request->amount ?? $lockedBooking->total_bill);
            }

            if ($amountToPay <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal pembayaran harus lebih dari Rp 0.'],
                ]);
            }

            // Cash validation & change calculation
            if ($isCash) {
                if (!isset($request->cash_received)) {
                    throw ValidationException::withMessages([
                        'cash_received' => ['Jumlah uang tunai yang diterima wajib diisi.'],
                    ]);
                }
                $cashReceived = (float)$request->cash_received;
                if ($cashReceived < $amountToPay) {
                    throw ValidationException::withMessages([
                        'cash_received' => [
                            'Jumlah uang tunai yang diterima (Rp ' . number_format($cashReceived, 0, ',', '.') . 
                            ') kurang dari total tagihan (Rp ' . number_format($amountToPay, 0, ',', '.') . ').'
                        ],
                    ]);
                }
                $cashChange = max(0, $cashReceived - $amountToPay);
            } else {
                $cashReceived = $amountToPay;
                $cashChange = 0.00;
            }

            $datePrefix = TimezoneService::businessDatePrefix($booking->business);
            $txCode = sprintf('TX-%s-%s', $datePrefix, strtoupper(substr((string) \Illuminate\Support\Str::ulid(), -8)));
            $receiptNumber = sprintf('REC-%s-%s-%s', $booking->affiliate->code ?? 'PST', $datePrefix, strtoupper(\Illuminate\Support\Str::random(6)));

            $recordedDeposit = (float)$lockedBooking->payments()
                ->where('type', 'deposit')
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'void'))
                ->sum('amount');
            $remainingDeposit = ($type === 'settlement' && (float)$lockedBooking->deposit_fee > 0)
                ? max(0.0, round((float)$lockedBooking->deposit_fee - $recordedDeposit, 2))
                : 0.0;
            $depositAmount = min($amountToPay, $remainingDeposit);
            $primaryTxAmount = max(0.0, round($amountToPay - $depositAmount, 2));

            $paymentTx = null;
            if ($primaryTxAmount > 0 || $depositAmount <= 0) {
                $paymentTx = PaymentTransaction::create([
                    'business_id' => $booking->business_id ?? $user->business_id,
                    'branch_id' => $cashierBranchId ?: null,
                    'shift_id' => $activeShift?->id,
                    'transaction_code' => $txCode,
                    'receipt_number' => $receiptNumber,
                    'external_reference' => $request->input('external_reference'),
                    'idempotency_key' => $idempotencyKey,
                    'booking_id' => $booking->id,
                    'payment_method_id' => $paymentMethod->id,
                    'processed_by' => $user->id,
                    'type' => $type,
                    'status' => 'completed',
                    'direction' => $type === 'refund' ? 'outflow' : 'inflow',
                    'amount' => $primaryTxAmount > 0 ? $primaryTxAmount : $amountToPay,
                    'cash_received' => $isCash ? max($primaryTxAmount, $cashReceived - $depositAmount) : $primaryTxAmount,
                    'cash_change' => $cashChange,
                    'notes' => $request->notes ?? ($type === 'penalty' ? 'Pelunasan denda via Kasir POS' : ($type === 'extension' ? 'Pembayaran perpanjangan sewa via Kasir POS' : 'Pembayaran sewa via Kasir POS')),
                    'transacted_at' => Carbon::now(),
                ]);
            }

            if ($depositAmount > 0) {
                $depTx = PaymentTransaction::create([
                    'business_id' => $booking->business_id ?? $user->business_id,
                    'branch_id' => $cashierBranchId ?: null,
                    'shift_id' => $activeShift?->id,
                    'transaction_code' => sprintf('TX-DEP-%s-%s', $datePrefix, strtoupper(substr((string) \Illuminate\Support\Str::ulid(), -8))),
                    'receipt_number' => sprintf('REC-DEP-%s-%s-%s', $booking->affiliate->code ?? 'PST', $datePrefix, strtoupper(\Illuminate\Support\Str::random(6))),
                    'idempotency_key' => $paymentTx ? null : $idempotencyKey,
                    'booking_id' => $booking->id,
                    'payment_method_id' => $paymentMethod->id,
                    'processed_by' => $user->id,
                    'type' => 'deposit',
                    'status' => 'completed',
                    'direction' => 'inflow',
                    'amount' => $depositAmount,
                    'cash_received' => $depositAmount,
                    'cash_change' => 0.00,
                    'notes' => 'Uang titipan jaminan sewa (deposit)',
                    'transacted_at' => Carbon::now(),
                ]);
                $paymentTx ??= $depTx;
            }

            // Update booking payment status
            $handoverCompleted = false;
            if ($type === 'settlement' || $type === 'extension' || $type === 'dp') {
                $newTotalPaid = $lockedBooking->netPaidAmount();
                $newPaymentStatus = ($newTotalPaid >= (float)$lockedBooking->total_bill) ? 'paid' : ($newTotalPaid > 0 ? 'partial' : 'unpaid');
                $lockedBooking->update([
                    'payment_status' => $newPaymentStatus,
                    'remaining_balance' => max(0.0, round((float)$lockedBooking->total_bill - $newTotalPaid, 2)),
                ]);

                if (
                    $request->boolean('is_handover_settlement') &&
                    in_array($lockedBooking->status, ['booked', 'reserved', 'confirmed', 'waiting_handover'], true)
                ) {
                    if ($newPaymentStatus !== 'paid') {
                        throw ValidationException::withMessages([
                            'amount' => ['Pembayaran pelunasan harus mencukupi sisa tagihan sebelum menyerahkan unit.'],
                        ]);
                    }

                    $lockedBooking = app(\App\Services\BookingService::class)->checkInBooking(
                        $lockedBooking,
                        [
                            'asset_unit_id' => $request->input('asset_unit_id'),
                            'collateral_type' => $request->input('collateral_type'),
                            'collateral_type_id' => $request->input('collateral_type_id'),
                            'collateral_type_name' => $request->input('collateral_type_name'),
                            'collateral_storage_slot' => $request->input('collateral_storage_slot'),
                            'collateral_detail' => $request->input('collateral_detail'),
                            'collateral_deposit_amount' => $request->input('collateral_deposit_amount'),
                        ],
                        $user
                    );
                    $handoverCompleted = true;
                }
            } elseif ($type === 'penalty') {
                $totalPenaltyPaid = (float)$lockedBooking->payments()
                    ->where('type', 'penalty')
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', 'completed');
                    })
                    ->sum('amount');
                $isRentalSettled = $lockedBooking->netPaidAmount(false) >= (float)$lockedBooking->total_bill;
                if ($isRentalSettled && $totalPenaltyPaid >= $netPenaltyDue) {
                    $lockedBooking->update(['payment_status' => 'paid']);
                }
            }

            // Security Audit Log
            AuditLogService::log(
                $user,
                'cashier.payment_processed',
                'PaymentTransaction',
                $txCode,
                [
                    'booking_code' => $booking->booking_code,
                    'amount' => $amountToPay,
                    'method' => $paymentMethod->name,
                    'cash_received' => $cashReceived,
                    'cash_change' => $cashChange,
                    'type' => $type,
                ],
                null,
                request()?->ip(),
                $booking->affiliate_id
            );

            return response()->json([
                'success' => true,
                'message' => 'Pembayaran kasir POS berhasil diproses.',
                'data' => [
                    'payment' => $paymentTx->load('paymentMethod'),
                    'booking' => $lockedBooking->fresh(['customer', 'payments.paymentMethod', 'items.asset.model', 'assetModel', 'assetUnit']),
                    'amount_due' => $amountToPay,
                    'cash_received' => $cashReceived,
                    'cash_change' => $cashChange,
                    'receipt_number' => $receiptNumber,
                    'handover_completed' => $handoverCompleted,
                ],
            ], 201);
        });
        } catch (\Illuminate\Database\UniqueConstraintViolationException | \Illuminate\Database\QueryException $e) {
            if ($idempotencyKey) {
                $existingTx = PaymentTransaction::where('business_id', $booking->business_id ?? $user->business_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingTx) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Pembayaran telah diproses sebelumnya (Idempotent).',
                        'data' => [
                            'transaction_id' => $existingTx->id,
                            'transaction_code' => $existingTx->transaction_code,
                            'receipt_number' => $existingTx->receipt_number,
                            'amount' => (float)$existingTx->amount,
                            'cash_received' => (float)$existingTx->cash_received,
                            'cash_change' => (float)$existingTx->cash_change,
                            'status' => $existingTx->status,
                            'payment' => $existingTx->load('paymentMethod'),
                            'is_idempotent' => true,
                        ],
                    ]);
                }
            }
            throw $e;
        }
            }
        );
    }

    /**
     * Get thermal receipt data for a payment transaction.
     */
    public function receipt(string $id): JsonResponse
    {
        $user = request()->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();
        $isSuperAdmin = $user && $user->isSuperAdmin();

        $txQuery = PaymentTransaction::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->with([
                'paymentMethod',
                'booking' => fn ($q) => $q->withoutGlobalScope(\App\Scopes\TenantScope::class),
                'booking.customer',
                'booking.items.asset.model',
                'booking.affiliate' => fn ($q) => $q->withoutGlobalScope(\App\Scopes\TenantScope::class),
                'booking.voucher' => fn ($q) => $q->withoutGlobalScope(\App\Scopes\TenantScope::class),
                'processedBy',
            ])
            ->where(function ($q) use ($id) {
                $q->where('id', $id)->orWhere('receipt_number', $id);
            });

        if ($businessId && !$isSuperAdmin && !$user?->isPlatformAdmin()) {
            $txQuery->where('business_id', $businessId);
        }

        $tx = $txQuery->firstOrFail();

        // Enforce business isolation
        if ($businessId && $tx->business_id && (int)$tx->business_id !== (int)$businessId && !$isSuperAdmin && !$user->isPlatformAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Transaksi bukan milik bisnis rental ini.',
            ], 403);
        }

        // Enforce branch isolation for branch staff
        if ($user && !$isSuperAdmin && !$user->isPlatformAdmin()) {
            $member = $tenantContext->getMember() ?? ($businessId ? $user->getBusinessMembership($businessId) : null);
            $isOwner = $member ? $member->isOwner() : false;

            if (!$isOwner) {
                $allowedBranches = $user->getBranchIdsForBusiness($businessId);
                if (empty($allowedBranches) && $user->affiliate_id) {
                    $allowedBranches = [(int)$user->affiliate_id];
                }
                // If the booking is not visible (filtered by the branch-restricted TenantScope),
                // it belongs to another branch: deny instead of dereferencing null.
                $txBranchId = $tx->booking ? (int)$tx->booking->affiliate_id : null;
                if ((!empty($allowedBranches) || $tenantContext->isBranchRestricted())
                    && ($txBranchId === null || !in_array($txBranchId, array_map('intval', $allowedBranches), true))) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda tidak memiliki hak akses struk cabang lain.',
                    ], 403);
                }
            }
        }

        $affiliate = $tx->booking->affiliate;
        $items = $tx->booking->items->map(function ($item) {
            return [
                'name' => $item->asset->model->name ?? 'Perangkat Apple',
                'asset_code' => $item->asset->asset_code ?? '',
                'price' => (float)$item->unit_price,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'receipt_number' => $tx->receipt_number,
                'transaction_code' => $tx->transaction_code,
                'outlet_name' => $affiliate->name ?? 'SewaKasir Central Hub',
                'outlet_address' => $affiliate->address ?? 'Pusat Rental Elektronik',
                'outlet_phone' => $affiliate->phone ?? '0812-3456-7890',
                'transacted_at' => $tx->transacted_at,
                'cashier_name' => $tx->processedBy->name ?? 'Kasir SewaKasir',
                'customer_name' => $tx->booking->customer->name ?? 'Pelanggan',
                'customer_phone' => $tx->booking->customer->phone ?? '',
                'customer_address' => $tx->booking->customer->address ?? '',
                'booking_code' => $tx->booking->booking_code,
                'duration_hours' => $tx->booking->duration_hours,
                'items' => $items,
                'subtotal' => (float)$tx->booking->subtotal_amount,
                'discount_amount' => (float)$tx->booking->discount_amount,
                'voucher_code' => $tx->booking->voucher->code ?? null,
                'total_amount' => (float)$tx->amount,
                'payment_method' => PaymentMethod::normalizeDisplayName($tx->paymentMethod, 'Tunai'),
                'type' => $tx->type,
                'type_label' => $tx->type === 'penalty'
                    ? 'Denda Keterlambatan (Late Return Penalty)'
                    : ($tx->type === 'extension' ? 'Perpanjangan Sewa' : 'Sewa Kontrak Pokok'),
                'cash_received' => (float)$tx->cash_received,
                'cash_change' => (float)$tx->cash_change,
            ],
        ]);
    }

    /**
     * Get closing shift summary for today or given date range.
     */
    public function closingSummary(Request $request): JsonResponse
    {
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');
        $dateParam = $request->get('date');

        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();
        $isSuperAdmin = $user && $user->isSuperAdmin();

        $business = $businessId ? \App\Models\Business::find($businessId) : null;
        $tz = $business?->timezone ?? 'Asia/Jakarta';
        $bounds = TimezoneService::resolveQueryBounds($startDate, $endDate, $dateParam, $tz);
        $start = $bounds['start_utc'];
        $end = $bounds['end_utc'];
        $dateLabel = $bounds['date_label'];

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwner = $member ? $member->isOwner() : ($isSuperAdmin || ($user && $user->isPlatformAdmin()));
        $canAccessConsolidated = $tenantContext->canAccessConsolidated() || $isOwner || $isSuperAdmin;

        $scope = $tenantContext->resolveBranchScope(
            $request,
            $businessId ? (int) $businessId : null,
            $canAccessConsolidated
        );
        if ($scope['error']) {
            return $scope['error'];
        }

        $targetBranchId = $scope['branch_id'];

        $baseQuery = PaymentTransaction::whereBetween('payment_transactions.transacted_at', [$start, $end]);

        if ($businessId) {
            $baseQuery->where(function ($q) use ($businessId) {
                $q->where('payment_transactions.business_id', $businessId)
                  ->orWhereHas('booking', function ($bq) use ($businessId) {
                      $bq->where('business_id', $businessId);
                  });
            });
        }

        if ($targetBranchId !== null) {
            $baseQuery->where(function ($q) use ($targetBranchId) {
                $q->where('payment_transactions.branch_id', $targetBranchId)
                  ->orWhere(function ($fallbackQ) use ($targetBranchId) {
                      $fallbackQ->whereNull('payment_transactions.branch_id')
                                ->whereHas('booking', fn($bq) => $bq->where('affiliate_id', $targetBranchId));
                  });
            });
        }

        $totalTransactions = (clone $baseQuery)->count();

        // Aggregate in SQL so a busy month does not hydrate every transaction row.
        $aggregateQuery = (clone $baseQuery)->where(function ($q) {
            $q->whereNull('payment_transactions.status')
              ->orWhere('payment_transactions.status', '!=', 'void');
        });

        $revenueExpr = "CASE
            WHEN payment_transactions.type IN ('deposit', 'deposit_refund') THEN 0
            WHEN payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow' THEN -payment_transactions.amount
            ELSE payment_transactions.amount
        END";

        $totals = (clone $aggregateQuery)
            ->selectRaw("COUNT(*) as total_count, COALESCE(SUM({$revenueExpr}), 0) as total_revenue")
            ->first();
        $totalRevenue = (float) ($totals->total_revenue ?? 0);

        $branchStats = [];
        if ($businessId) {
            $affiliates = \App\Models\Affiliate::where('business_id', $businessId)
                ->where('is_active', true)
                ->get();
            foreach ($affiliates as $aff) {
                $branchStats[$aff->id] = [
                    'branch_id' => $aff->id,
                    'branch_name' => $aff->name,
                    'branch_code' => $aff->code,
                    'is_central' => (bool)$aff->is_central,
                    'transaction_count' => 0,
                    'total_revenue' => 0.00,
                    'cash_revenue' => 0.00,
                    'non_cash_revenue' => 0.00,
                ];
            }
        }

        $typeBreakdown = [
            'rental' => ['label' => 'Sewa Kontrak Pokok', 'count' => 0, 'total' => 0.00],
            'extension' => ['label' => 'Perpanjangan Sewa', 'count' => 0, 'total' => 0.00],
            'penalty' => ['label' => 'Denda Keterlambatan (Late Return Penalty)', 'count' => 0, 'total' => 0.00],
            'refund' => ['label' => 'Pengembalian Dana / Titipan Jaminan (Refund)', 'count' => 0, 'total' => 0.00],
        ];

        $methodRows = (clone $aggregateQuery)
            ->whereNotIn('payment_transactions.type', ['deposit', 'deposit_refund'])
            ->selectRaw("payment_transactions.payment_method_id,
                COUNT(*) as total_count,
                SUM(CASE WHEN payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow' THEN -payment_transactions.amount ELSE payment_transactions.amount END) as total_amount")
            ->groupBy('payment_transactions.payment_method_id')
            ->get();

        $methodsMap = PaymentMethod::whereIn('id', $methodRows->pluck('payment_method_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $breakdown = [];
        foreach ($methodRows as $row) {
            $method = $methodsMap->get($row->payment_method_id);
            $name = $method ? $method->displayLabel() : 'Lainnya';
            $breakdown[$name] = [
                'count' => (int) $row->total_count,
                'total' => (float) $row->total_amount,
            ];
        }

        $typeRows = (clone $aggregateQuery)
            ->whereNotIn('payment_transactions.type', ['deposit', 'deposit_refund'])
            ->selectRaw("COALESCE(payment_transactions.type, 'settlement') as tx_type,
                COUNT(*) as total_count,
                SUM(payment_transactions.amount) as total_amount")
            ->groupBy('tx_type')
            ->get();

        foreach ($typeRows as $row) {
            $txType = $row->tx_type;
            $key = in_array($txType, ['extension', 'penalty', 'refund'], true) ? $txType : 'rental';
            $typeBreakdown[$key]['count'] += (int) $row->total_count;
            $typeBreakdown[$key]['total'] += (float) $row->total_amount;
        }

        $affiliatesMap = $businessId
            ? \App\Models\Affiliate::where('business_id', $businessId)->get()->keyBy('id')
            : collect();

        $branchRows = (clone $aggregateQuery)
            ->leftJoin('bookings as b', 'b.id', '=', 'payment_transactions.booking_id')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'payment_transactions.payment_method_id')
            ->whereNotIn('payment_transactions.type', ['deposit', 'deposit_refund'])
            ->selectRaw("COALESCE(payment_transactions.branch_id, b.affiliate_id) as b_id,
                COUNT(*) as total_count,
                SUM(CASE WHEN payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow' THEN -payment_transactions.amount ELSE payment_transactions.amount END) as total_revenue,
                SUM(CASE WHEN COALESCE(UPPER(pm.code), '') = 'CASH' AND (payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow') THEN -payment_transactions.amount WHEN COALESCE(UPPER(pm.code), '') = 'CASH' THEN payment_transactions.amount ELSE 0 END) as cash_revenue,
                SUM(CASE WHEN COALESCE(UPPER(pm.code), '') <> 'CASH' AND (payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow') THEN -payment_transactions.amount WHEN COALESCE(UPPER(pm.code), '') <> 'CASH' THEN payment_transactions.amount ELSE 0 END) as non_cash_revenue")
            ->groupBy('b_id')
            ->get();

        foreach ($branchRows as $row) {
            $bId = $row->b_id;
            if ($bId === null) {
                continue;
            }

            if (!isset($branchStats[$bId])) {
                $branchModel = $affiliatesMap->get($bId) ?? \App\Models\Affiliate::find($bId);
                $branchStats[$bId] = [
                    'branch_id' => $bId,
                    'branch_name' => $branchModel?->name ?? ('Cabang #' . $bId),
                    'branch_code' => $branchModel?->code ?? 'CBG',
                    'is_central' => (bool) ($branchModel?->is_central ?? false),
                    'transaction_count' => 0,
                    'total_revenue' => 0.00,
                    'cash_revenue' => 0.00,
                    'non_cash_revenue' => 0.00,
                ];
            }

            $branchStats[$bId]['transaction_count'] = (int) $row->total_count;
            $branchStats[$bId]['total_revenue'] = (float) $row->total_revenue;
            $branchStats[$bId]['cash_revenue'] = (float) $row->cash_revenue;
            $branchStats[$bId]['non_cash_revenue'] = (float) $row->non_cash_revenue;
        }

        $cashTotals = (clone $aggregateQuery)
            ->join('payment_methods as pm', 'pm.id', '=', 'payment_transactions.payment_method_id')
            ->whereRaw("UPPER(pm.code) = 'CASH'")
            ->selectRaw("COALESCE(SUM(CASE
                    WHEN payment_transactions.type = 'deposit' THEN payment_transactions.amount
                    WHEN payment_transactions.type = 'deposit_refund' THEN 0
                    WHEN payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow' THEN 0
                    ELSE payment_transactions.amount
                END), 0) as inflow,
                COALESCE(SUM(CASE
                    WHEN payment_transactions.type IN ('deposit_refund', 'refund') OR payment_transactions.direction = 'outflow' THEN payment_transactions.amount
                    ELSE 0
                END), 0) as outflow")
            ->first();

        $drawerCashInflow = (float) ($cashTotals->inflow ?? 0);
        $drawerCashOutflow = (float) ($cashTotals->outflow ?? 0);

        $branchBreakdownList = array_values($branchStats);
        if ($targetBranchId !== null) {
            $branchBreakdownList = array_values(array_filter($branchBreakdownList, fn($b) => $b['branch_id'] === $targetBranchId));
        }

        // Fetch Branch Operating Expenses in this period
        $expenseQuery = \App\Models\BranchExpense::whereBetween(DB::raw('COALESCE(branch_expenses.disbursed_at, branch_expenses.created_at)'), [$start, $end])
            ->whereIn('status', ['approved', 'disbursed']);

        if ($businessId) {
            $expenseQuery->where('business_id', $businessId);
        }
        if ($targetBranchId !== null) {
            $expenseQuery->where('branch_id', $targetBranchId);
        }

        $expenses = $expenseQuery->latest('created_at')->get();
        $totalExpenses = 0.00;
        $cashDrawerExpenses = 0.00;
        $expenseCategoryBreakdown = [];

        foreach ($expenses as $exp) {
            if ($exp->status === 'void') {
                continue;
            }
            $expAmt = (float)$exp->amount;
            $totalExpenses += $expAmt;
            if ($exp->payment_source === 'cash_drawer') {
                $cashDrawerExpenses += $expAmt;
            }
            $cat = $exp->category ?? 'other';
            if (!isset($expenseCategoryBreakdown[$cat])) {
                $expenseCategoryBreakdown[$cat] = ['count' => 0, 'total' => 0.00];
            }
            $expenseCategoryBreakdown[$cat]['count']++;
            $expenseCategoryBreakdown[$cat]['total'] += $expAmt;
        }

        // Active shift & opening float if single branch
        $activeShiftData = null;
        $openingFloat = 0.00;
        $hasOpenShift = false;
        if ($targetBranchId !== null) {
            $activeShift = \App\Models\CashDrawerShift::where('branch_id', $targetBranchId)
                ->where('status', 'open')
                ->latest('opened_at')
                ->first();

            if ($activeShift) {
                $hasOpenShift = true;
                $openingFloat = (float)$activeShift->opening_cash_float;

                // True Blind Close: redact expected_cash_now and cash movement totals while shift is open
                $activeShiftData = [
                    'id' => $activeShift->id,
                    'shift_number' => $activeShift->shift_number,
                    'opened_at' => $activeShift->opened_at->toIso8601String(),
                    'opening_cash_float' => $openingFloat,
                    'status' => $activeShift->status,
                    'is_blind_close' => true,
                ];
            }
        }

        $cashReconciliation = [
            'is_blind_close' => $hasOpenShift,
            'opening_cash_float' => (float)$openingFloat,
            'active_shift' => $activeShiftData,
        ];

        $shouldRedactBlindTotals = $hasOpenShift && !$isOwner;

        // Full True Blind Close: only expose cash drawer totals when no open shift is active.
        if ($hasOpenShift) {
            foreach ($breakdown as $methodKey => &$methodStats) {
                $lowerKey = strtolower((string)$methodKey);
                if ($lowerKey === 'cash' || str_contains($lowerKey, 'tunai')) {
                    $methodStats['total'] = null;
                    $methodStats['is_blind_close'] = true;
                }
            }
            unset($methodStats);

            foreach ($branchBreakdownList as &$branchItem) {
                if ((int)$branchItem['branch_id'] === (int)$targetBranchId) {
                    $branchItem['cash_revenue'] = null;
                    if ($shouldRedactBlindTotals) {
                        $branchItem['total_revenue'] = null;
                    }
                    $branchItem['is_blind_close'] = true;
                }
            }
            unset($branchItem);
        } else {
            $periodShifts = \App\Models\CashDrawerShift::query()
                ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
                ->when($targetBranchId !== null, fn ($q) => $q->where('branch_id', $targetBranchId))
                ->where(function ($q) use ($start, $end) {
                    $q->whereBetween('opened_at', [$start, $end])
                      ->orWhereBetween('closed_at', [$start, $end]);
                })
                ->get();

            $openingFloat = (float)$periodShifts->sum('opening_cash_float');
            $periodShiftIds = $periodShifts->pluck('id')->all();
            $periodDrawerExpenses = !empty($periodShiftIds)
                ? (float)\App\Models\BranchExpense::whereIn('shift_id', $periodShiftIds)
                    ->where('payment_source', 'cash_drawer')
                    ->where('status', 'disbursed')
                    ->sum('amount')
                : (float)$cashDrawerExpenses;

            // Scope closed-shift cash inflows/outflows to shift_id so overnight shifts include pre-midnight drawer activity
            $shiftCashInflow = $drawerCashInflow;
            $shiftCashOutflow = $drawerCashOutflow;
            if (!empty($periodShiftIds)) {
                $shiftCashTotals = PaymentTransaction::query()
                    ->join('payment_methods as pm', 'pm.id', '=', 'payment_transactions.payment_method_id')
                    ->whereIn('payment_transactions.shift_id', $periodShiftIds)
                    ->where(function ($q) {
                        $q->whereNull('payment_transactions.status')
                          ->orWhere('payment_transactions.status', '!=', 'void');
                    })
                    ->whereRaw("UPPER(pm.code) = 'CASH'")
                    ->selectRaw("COALESCE(SUM(CASE
                            WHEN payment_transactions.type = 'deposit' THEN payment_transactions.amount
                            WHEN payment_transactions.type = 'deposit_refund' THEN 0
                            WHEN payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow' THEN 0
                            ELSE payment_transactions.amount
                        END), 0) as inflow,
                        COALESCE(SUM(CASE
                            WHEN payment_transactions.type IN ('deposit_refund', 'refund') OR payment_transactions.direction = 'outflow' THEN payment_transactions.amount
                            ELSE 0
                        END), 0) as outflow")
                    ->first();

                $shiftCashInflow = (float) ($shiftCashTotals->inflow ?? 0);
                $shiftCashOutflow = (float) ($shiftCashTotals->outflow ?? 0);
            }

            $cashReconciliation['opening_cash_float'] = $openingFloat;
            $cashReconciliation['net_cash_revenue'] = (float)($shiftCashInflow - $shiftCashOutflow);
            $cashReconciliation['cash_drawer_expenses'] = $periodDrawerExpenses;
            $cashReconciliation['expected_cash_in_drawer'] = (float)max(
                0.00,
                $openingFloat + $shiftCashInflow - $shiftCashOutflow - $periodDrawerExpenses
            );
        }

        $perPage = max(1, min(50, (int) $request->get('per_page', $request->get('limit', 50))));
        $recentTransactionsPaginator = (clone $baseQuery)
            ->with([
                'paymentMethod',
                'branch',
                'booking' => fn($q) => $q->withoutGlobalScope(\App\Scopes\TenantScope::class),
                'booking.affiliate',
                'booking.customer',
                'booking.items.asset.model',
                'processedBy',
                'voidBy'
            ])
            ->latest('payment_transactions.transacted_at')
            ->paginate($perPage);

        $recentTransactions = $recentTransactionsPaginator->getCollection()->map(function ($tx) use ($shouldRedactBlindTotals) {
            $methodCode = strtoupper((string) ($tx->paymentMethod?->code ?? ''));
            $methodNameLower = strtolower((string) ($tx->paymentMethod?->name ?? ''));
            $isCashTx = $methodCode === 'CASH'
                || str_contains($methodNameLower, 'tunai')
                || str_contains($methodNameLower, 'cash');
            $redactCashAmount = $shouldRedactBlindTotals && $isCashTx;

            return [
                'id' => $tx->id,
                'transaction_code' => $tx->transaction_code,
                'receipt_number' => $tx->receipt_number,
                'booking_id' => $tx->booking_id,
                'booking_code' => $tx->booking?->booking_code,
                'customer_name' => $tx->booking?->customer?->name ?? 'Pelanggan',
                'customer_phone' => $tx->booking?->customer?->phone ?? '',
                'branch_id' => $tx->branch_id ?? $tx->booking?->affiliate_id,
                'branch_name' => $tx->branch?->name ?? ($tx->booking?->affiliate?->name ?? ($tx->booking?->affiliate_id ? 'Cabang #' . $tx->booking->affiliate_id : 'Tidak Teridentifikasi')),
                'is_central' => (bool)($tx->branch?->is_central ?? ($tx->booking?->affiliate?->is_central ?? false)),
                'status' => $tx->status ?? 'completed',
                'direction' => $tx->direction ?? ($tx->type === 'refund' ? 'outflow' : 'inflow'),
                'cashier_name' => $tx->processedBy?->name ?? 'Kasir',
                'amount' => $redactCashAmount ? null : (float)$tx->amount,
                'is_blind_close' => $redactCashAmount,
                'payment_method' => PaymentMethod::normalizeDisplayName($tx->paymentMethod, 'Tunai'),
                'type' => $tx->type,
                'type_label' => match ($tx->type) {
                    'penalty' => 'Denda Keterlambatan (Late Return Penalty)',
                    'extension' => 'Perpanjangan Sewa',
                    'refund' => 'Pengembalian Dana / Deposit (Refund)',
                    'deposit' => 'Titipan Jaminan (Deposit)',
                    'deposit_refund' => 'Pengembalian Deposit Jaminan',
                    'dp' => 'Uang Muka (DP)',
                    default => 'Sewa Kontrak Pokok',
                },
                'cash_received' => $redactCashAmount ? null : (float)$tx->cash_received,
                'cash_change' => $redactCashAmount ? null : (float)$tx->cash_change,
                'notes' => $tx->notes,
                'transacted_at' => $tx->transacted_at?->toISOString() ?? (string)$tx->transacted_at,
                'void_reason' => $tx->void_reason,
                'void_by' => $tx->voidBy?->name,
                'items_summary' => $tx->booking?->items?->map(function ($item) {
                    $mName = $item->asset?->model?->name ?? 'Perangkat Apple';
                    $sn = $item->asset?->serial_number;
                    $imei = $item->asset?->imei_1;
                    $desc = $mName;
                    if ($sn) $desc .= ' (SN: ' . $sn . ')';
                    elseif ($imei) $desc .= ' (IMEI: ' . $imei . ')';
                    return $desc;
                })->join(', '),
            ];
        });

        $responseData = [
            'branch_id' => $targetBranchId,
            'is_consolidated' => $targetBranchId === null,
            'is_blind_close' => $hasOpenShift,
            'date' => $dateLabel,
            'start_date' => $bounds['start_date'],
            'end_date' => $bounds['end_date'],
            'timezone' => $tz,
            'total_revenue' => $shouldRedactBlindTotals ? null : (float)$totalRevenue,
            'total_transactions' => (int)$totalTransactions,
            'total_expenses' => (float)$totalExpenses,
            'expense_breakdown' => (object)$expenseCategoryBreakdown,
            'cash_reconciliation' => $cashReconciliation,
            'breakdown_by_type' => (object)$typeBreakdown,
            'breakdown_by_method' => (object)$breakdown,
            'breakdown_by_branch' => $branchBreakdownList,
            'recent_transactions' => $recentTransactions,
            'transactions_pagination' => [
                'current_page' => $recentTransactionsPaginator->currentPage(),
                'last_page' => $recentTransactionsPaginator->lastPage(),
                'per_page' => $recentTransactionsPaginator->perPage(),
                'total' => $recentTransactionsPaginator->total(),
            ],
        ];

        if (!$hasOpenShift) {
            $responseData['cash_drawer_expenses'] = (float)$cashDrawerExpenses;
        }

        return response()->json([
            'success' => true,
            'data' => $responseData,
        ]);
    }

    /**
     * Void a payment transaction.
     * Enforces authority (Manager PIN or Owner/Admin role), marks status void,
     * recalibrates linked booking payment status, and writes security audit log.
     */
    public function voidTransaction(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|min:5|max:255',
            'manager_pin' => 'nullable|string',
        ]);

        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId() ?? $user->current_business_id ?? $user->business_id;

        $transaction = PaymentTransaction::with('booking')
            ->where('id', $id)
            ->where('business_id', $businessId)
            ->firstOrFail();

        $txBranchId = $transaction->branch_id ?? $transaction->booking?->affiliate_id;
        if ($tenantContext->isBranchRestricted() && (!$txBranchId || !$tenantContext->canAccessBranch((int)$txBranchId))) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses untuk membatalkan transaksi cabang lain.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        if ($transaction->status === 'void') {
            return response()->json([
                'success' => false,
                'message' => 'Transaksi ini sudah dibatalkan (void) sebelumnya.',
            ], 422);
        }

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->role === 'admin') : ($user->isSuperAdmin() || $user->isPlatformAdmin());

        $voidedByUserId = $user->id;

        if (!$isOwnerOrAdmin) {
            $branchId = $txBranchId ?? $user->affiliate_id;
            $matchingManager = ManagerPinVerificationService::verify(
                $user,
                $request->manager_pin,
                $businessId ? (int)$businessId : null,
                $branchId ? (int)$branchId : null,
                'Pembatalan transaksi pembayaran kasir wajib disetujui menggunakan PIN Manager Cabang.',
                $request->ip(),
                'PaymentTransaction'
            );
            $voidedByUserId = $matchingManager->id;
        }

        return DB::transaction(function () use ($transaction, $request, $voidedByUserId, $user) {
            $transaction->status = 'void';
            $transaction->void_reason = $request->reason;
            $transaction->void_by = $voidedByUserId;
            $transaction->save();

            // Authoritatively recalculate linked booking remaining_balance & payment_status
            if ($transaction->booking_id) {
                $booking = Booking::withoutGlobalScopes()->lockForUpdate()->find($transaction->booking_id);
                if ($booking) {
                    $booking->recalculateFinancials();
                }
            }

            AuditLogService::log(
                $user,
                'cashier.transaction_voided',
                'PaymentTransaction',
                $transaction->transaction_code,
                [
                    'reason' => $request->reason,
                    'amount' => (float)$transaction->amount,
                    'void_by' => $voidedByUserId,
                    'booking_id' => $transaction->booking_id,
                ],
                null,
                request()?->ip(),
                $transaction->branch_id
            );

            return response()->json([
                'success' => true,
                'message' => 'Transaksi ' . ($transaction->receipt_number ?? $transaction->transaction_code) . ' berhasil dibatalkan (void).',
                'data' => [
                    'id' => $transaction->id,
                    'transaction_code' => $transaction->transaction_code,
                    'status' => $transaction->status,
                    'void_reason' => $transaction->void_reason,
                    'void_by' => $transaction->voidBy?->name ?? 'Manager',
                ],
            ]);
        });
    }
}
