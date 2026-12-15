<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\RentalUnitExchange;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BookingAvailabilityService;
use App\Services\BookingService;
use App\Services\ExchangeService;
use App\Services\IdempotencyService;
use App\Services\LateFeeCalculatorService;
use App\Services\ManagerPinVerificationService;
use App\Services\ReturnService;
use App\Services\ShiftEnforcementService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    public function __construct(
        protected BookingService $bookingService,
        protected ReturnService $returnService,
        protected ExchangeService $exchangeService,
        protected BookingAvailabilityService $availabilityService,
        protected LateFeeCalculatorService $lateFeeCalculator
    ) {}

    /**
     * List bookings filtered by status, date, or query.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();
        $isSuperAdmin = $user && $user->isSuperAdmin();
        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwner = $member ? $member->isOwner() : ($isSuperAdmin || ($user && $user->isPlatformAdmin()));

        $query = Booking::with([
            'business',
            'customer',
            'returnInspection',
            'assetModel.category',
            'assetModel.pricingTiers' => function ($pq) {
                $pq->where('is_active', true)->orderBy('duration_hours', 'asc');
            },
            'assetUnit.model',
            'items.asset.model.category',
            'items.asset.model.pricingTiers' => function ($pq) {
                $pq->where('is_active', true)->orderBy('duration_hours', 'asc');
            },
            'items.assetModel.category',
            'payments.paymentMethod',
            'payments.processedBy',
            'exchanges.oldAsset.model',
            'exchanges.newAsset.model',
            'exchanges.handler',
            'exchanges.manager',
            'exchanges.payment.paymentMethod',
            'affiliate',
            'creator',
        ]);

        $canAccessConsolidated = $tenantContext->canAccessConsolidated() || $isOwner || $isSuperAdmin;

        $scope = $tenantContext->resolveBranchScope(
            $request,
            $businessId ? (int) $businessId : null,
            $canAccessConsolidated,
            false,
            false,
            null,
            false,
            404,
            true
        );
        if ($scope['error']) {
            return $scope['error'];
        }

        $branchId = $scope['branch_id'];

        if ($scope['all_branches'] || $branchId !== null) {
            $query->withoutGlobalScope(\App\Scopes\TenantScope::class);
            if ($businessId) {
                $query->where('bookings.business_id', $businessId);
            } elseif (!$isSuperAdmin) {
                $query->whereRaw('0 = 1');
            }
            if ($branchId !== null) {
                $query->where('bookings.affiliate_id', (int) $branchId);
            }
        }

        if ($request->filled('status')) {
            if ($request->status === 'overdue') {
                $query->where('bookings.status', 'rented')
                      ->where('bookings.end_at', '<=', Carbon::now());
            } elseif ($request->status === 'booked') {
                $query->whereIn('bookings.status', ['booked', 'reserved', 'confirmed', 'late_pickup']);
            } elseif ($request->status === 'active') {
                $query->whereIn('bookings.status', ['rented', 'active']);
            } else {
                $query->where('bookings.status', $request->status);
            }
        }

        if ($request->has('payment_status')) {
            $query->where('bookings.payment_status', $request->payment_status);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('bookings.booking_code', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%");
                  })
                  ->orWhereHas('assetModel', function ($mq) use ($search) {
                      $mq->where('name', 'like', "%{$search}%")
                         ->orWhere('brand', 'like', "%{$search}%");
                  })
                  ->orWhereHas('items.asset', function ($aq) use ($search) {
                      $aq->where('asset_code', 'like', "%{$search}%")
                         ->orWhere('serial_number', 'like', "%{$search}%")
                         ->orWhereHas('model', function ($mq) use ($search) {
                             $mq->where('name', 'like', "%{$search}%")
                                ->orWhere('brand', 'like', "%{$search}%");
                         });
                  });
            });
        }

        $perPage = max(1, min(50, (int) $request->get('per_page', 15)));
        $bookings = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $bookings,
        ]);
    }

    /**
     * Create direct counter rental transaction or scheduled reservation (`booked`).
     */
    public function store(Request $request): JsonResponse
    {
        $isScheduled = $request->has('is_scheduled')
            ? $request->boolean('is_scheduled')
            : ($request->input('booking_mode') === 'scheduled' || $request->input('status') === 'booked');

        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId() ?? $request->user()?->business_id;

        $isAllBranches = $request->boolean('all_branches')
            || in_array((string) $request->input('branch_id'), ['all', '-1'], true)
            || in_array((string) $request->input('affiliate_id'), ['all', '-1'], true);

        if ($isAllBranches) {
            throw ValidationException::withMessages([
                'branch_id' => ['Cabang aktif wajib dipilih (mode Semua Cabang tidak dapat digunakan untuk membuat booking).'],
            ]);
        }

        if ($request->filled('branch_id') && $request->filled('affiliate_id') && (int) $request->input('branch_id') !== (int) $request->input('affiliate_id')) {
            throw ValidationException::withMessages([
                'branch_id' => ['Parameter branch_id dan affiliate_id tidak sesuai.'],
            ]);
        }

        if (!$request->filled('branch_id')) {
            $fallbackBranchId = $request->input('affiliate_id')
                ?? ($request->header('X-Branch-Id') ?: null)
                ?? $tenantContext->getBranchId()
                ?? ($tenantContext->isBranchRestricted() ? $request->user()?->affiliate_id : null);
            if ($fallbackBranchId !== null && $fallbackBranchId !== '' && $fallbackBranchId !== 'null') {
                $request->merge(['branch_id' => $fallbackBranchId]);
            }
        }

        if ($request->filled('unit_id') && !$request->filled('asset_unit_id') && !$request->filled('asset_ids')) {
            $request->merge([
                'asset_unit_id' => $request->input('unit_id'),
                'asset_ids' => $isScheduled ? null : [(int) $request->input('unit_id')],
            ]);
        }

        $request->validate([
            'is_scheduled' => 'nullable|boolean',
            'booking_mode' => 'nullable|in:direct,scheduled',
            'status' => 'nullable|in:rented,active,booked',
            'customer_id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('customers', 'id')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'branch_id' => [
                'required',
                'integer',
                \Illuminate\Validation\Rule::exists('affiliates', 'id')->where(function ($q) use ($businessId) {
                    $q->where('is_active', true);
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'affiliate_id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('affiliates', 'id')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'required|string|max:30',
            'customer_email' => 'nullable|email',
            'customer_address' => 'nullable|string',
            'identity_type' => 'nullable|in:KTP,SIM,KK,PASSPORT,KARTU_PELAJAR',
            'identity_number' => 'nullable|string|max:100',
            'identity_photo' => 'nullable',
            'identity_photo_base64' => 'nullable|string',
            'asset_model_id' => 'nullable|integer',
            'device_model_id' => 'nullable|integer',
            'asset_unit_id' => 'nullable|integer',
            'asset_ids' => ($isScheduled ? 'nullable' : 'required') . '|array' . ($isScheduled ? '' : '|min:1'),
            'asset_ids.*' => 'integer',
            'addon_asset_ids' => 'nullable|array',
            'addon_asset_ids.*' => 'integer',
            'duration_hours' => 'nullable|integer|min:1',
            'duration_unit' => 'nullable|string|in:hour,day,week,month',
            'duration_value' => 'nullable|integer|min:1',
            'start_at' => $isScheduled
                ? 'required|date|after_or_equal:' . now()->subMinutes(5)->toDateTimeString()
                : 'nullable|date',
            'deposit_fee' => 'nullable|numeric|min:0',
            'voucher_code' => 'nullable|string',
            'manual_discount_amount' => 'nullable|numeric|min:0',
            'manual_discount_reason' => 'nullable|string',
            'manager_pin' => 'nullable|string',
            'payment_method_id' => (($isScheduled
                || ($request->has('paid_amount') && $request->input('paid_amount') !== null && (float) $request->input('paid_amount') <= 0)
                || ($request->has('total_amount') && $request->input('total_amount') !== null && (float) $request->input('total_amount') <= 0)
                || $request->filled('voucher_code'))
                ? 'nullable'
                : 'required_without_all:payment_method,payment_channel') . '|nullable|integer|exists:payment_methods,id',
            'payment_method' => 'nullable|string|max:50',
            'payment_channel' => 'nullable|string|max:50',
            'total_amount' => 'nullable|numeric|min:0',
            'paid_amount' => 'nullable|numeric|min:0',
            'dp_amount' => 'nullable|numeric|min:0',
            'cash_received' => 'nullable|numeric|min:0',
            'collateral_type' => 'nullable|string|max:100',
            'collateral_type_id' => 'nullable|string|max:64',
            'collateral_type_name' => 'nullable|string|max:100',
            'collateral_storage_slot' => 'nullable|string|max:100',
            'collateral_detail' => 'nullable|string|max:150',
            'collateral_deposit_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'external_reference' => 'nullable|string|max:100',
            'unit_prices' => 'nullable|array',
            'unit_prices.*' => 'numeric|min:0',
            'idempotency_key' => 'nullable|string|max:64',
        ], [
            'branch_id.required' => 'Cabang aktif wajib dipilih untuk membuat booking.',
            'branch_id.exists' => 'Cabang tidak valid atau tidak dimiliki oleh bisnis ini.',
            'start_at.required' => 'Waktu pengambilan wajib diisi untuk booking terjadwal.',
            'start_at.after_or_equal' => 'Pilih waktu dan tanggal di masa mendatang untuk booking terjadwal.',
        ]);

        $payload = $request->all();
        $payload['branch_id'] = (int) $request->input('branch_id');
        $payload['affiliate_id'] = (int) $request->input('branch_id');
        $idempotencyKey = $request->header('X-Idempotency-Key') ?? $request->input('idempotency_key');
        if (!empty($idempotencyKey)) {
            $payload['idempotency_key'] = (string)$idempotencyKey;
        }

        $findExistingByIdempotency = function () use ($idempotencyKey, $businessId): ?Booking {
            if (empty($idempotencyKey)) {
                return null;
            }
            $existingBooking = Booking::withoutGlobalScopes()
                ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (!$existingBooking) {
                $existingTx = PaymentTransaction::withoutGlobalScopes()
                    ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                $existingBooking = $existingTx?->booking_id
                    ? Booking::withoutGlobalScopes()
                        ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
                        ->find($existingTx->booking_id)
                    : null;
            }

            return $existingBooking?->load([
                'items.asset.model',
                'items.assetModel',
                'assetModel',
                'assetUnit',
                'customer',
                'payments.paymentMethod',
                'voucher',
                'affiliate',
            ]);
        };

        $replayIdempotentBooking = function (Booking $existingBooking) use ($tenantContext): JsonResponse {
            // Never leak another branch's booking when a branch-restricted user reuses a key.
            if ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int) $existingBooking->affiliate_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kunci idempotensi sudah digunakan untuk permintaan yang berbeda.',
                    'code' => 'IDEMPOTENCY_PAYLOAD_MISMATCH',
                ], 409);
            }

            return response()->json([
                'success' => true,
                'message' => 'Transaksi booking telah diproses sebelumnya (Idempotent).',
                'is_idempotent' => true,
                'data' => $existingBooking,
            ], 200)->header('X-Idempotent-Replay', 'true');
        };

        $headerBranchId = $request->header('X-Branch-Id') ? (int)$request->header('X-Branch-Id') : null;
        if (!empty($payload['affiliate_id']) && $headerBranchId && (int)$payload['affiliate_id'] !== $headerBranchId) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'affiliate_id' => ['Cabang transaksi tidak sesuai dengan cabang aktif yang dipilih.'],
            ]);
        }
        if (empty($payload['affiliate_id']) && $headerBranchId) {
            $payload['affiliate_id'] = $headerBranchId;
        }

        return IdempotencyService::execute(
            $request,
            $businessId ? (int) $businessId : null,
            'booking.store',
            function () use ($isScheduled, $payload, $headerBranchId, $request, $findExistingByIdempotency, $replayIdempotentBooking): JsonResponse {
                if ($existingBooking = $findExistingByIdempotency()) {
                    return $replayIdempotentBooking($existingBooking);
                }

                try {
                    if ($isScheduled) {
                        $booking = $this->bookingService->createScheduledBooking($payload, $request->user());
                        return response()->json([
                            'success' => true,
                            'message' => 'Booking terjadwal berhasil dibuat.',
                            'data' => $booking,
                        ], 201);
                    }

                    // Strict pre-checkout active shift enforcement
                    $targetBranchId = (int)($payload['affiliate_id'] ?? $headerBranchId ?? $request->user()->affiliate_id);
                    $activeShift = null;
                    if (!empty($payload['shift_id'])) {
                        $activeShift = \App\Models\CashDrawerShift::where('id', $payload['shift_id'])
                            ->where('branch_id', $targetBranchId)
                            ->where('status', 'open')
                            ->first();
                    }
                    $activeShift = $activeShift ?? ShiftEnforcementService::requireActiveShift(
                        $targetBranchId,
                        $request->user(),
                        true,
                        'memproses transaksi'
                    );

                    $booking = $this->bookingService->createCounterRental($payload, $request->user());

                    return response()->json([
                        'success' => true,
                        'message' => 'Transaksi sewa berhasil dibuat dan unit langsung aktif disewa.',
                        'data' => $booking,
                    ], 201);
                } catch (\Illuminate\Database\UniqueConstraintViolationException | \Illuminate\Database\QueryException $e) {
                    if ($existingBooking = $findExistingByIdempotency()) {
                        return $replayIdempotentBooking($existingBooking);
                    }
                    throw $e;
                }
            }
        );
    }

    /**
     * Get booking details by ID or code.
     */
    public function show(string $id): JsonResponse
    {
        $booking = Booking::with([
            'business',
            'customer.identities',
            'assetModel.category',
            'assetModel.pricingTiers' => function ($pq) {
                $pq->where('is_active', true)->orderBy('duration_hours', 'asc');
            },
            'assetUnit.model',
            'items.asset.model.category',
            'items.asset.model.pricingTiers' => function ($pq) {
                $pq->where('is_active', true)->orderBy('duration_hours', 'asc');
            },
            'items.assetModel.category',
            'payments.paymentMethod',
            'payments.processedBy',
            'voucher',
            'extensions.extender',
            'returnInspection.inspector',
            'exchanges.oldAsset.model',
            'exchanges.newAsset.model',
            'exchanges.handler',
            'exchanges.manager',
            'exchanges.payment.paymentMethod',
            'creator',
            'affiliate'
        ])
        ->where(function ($q) use ($id) {
            $q->where('id', $id)->orWhere('booking_code', $id);
        })
        ->firstOrFail();

        $payload = $booking->toArray();
        $breakdown = $this->lateFeeCalculator->calculate($booking);
        $payload['late_fee_breakdown'] = $breakdown;
        $payload['late_fee_preview'] = $breakdown;

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    /**
     * Preview deterministic late fee breakdown for a booking return.
     */
    public function lateFeePreview(Request $request, int $id): JsonResponse
    {
        $booking = Booking::with(['business', 'items.asset.model', 'items.assetModel'])
            ->findOrFail($id);

        $businessTz = $booking->business?->timezone ?: 'Asia/Jakarta';
        $returnedAt = null;
        if ($request->filled('returned_at')) {
            $rawReturnedAt = (string) $request->query('returned_at');
            if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $rawReturnedAt)) {
                $returnedAt = Carbon::parse($rawReturnedAt)->setTimezone($businessTz);
            } else {
                $returnedAt = Carbon::parse($rawReturnedAt, $businessTz);
            }
        }

        $breakdown = $this->lateFeeCalculator->calculate($booking, $returnedAt);

        return response()->json([
            'success' => true,
            'data' => $breakdown,
            'late_fee_breakdown' => $breakdown,
        ]);
    }

    /**
     * Add rental hours extension.
     */
    public function extend(Request $request, int $id): JsonResponse
    {
        if (!$request->filled('additional_hours') && $request->filled('hours_delta')) {
            $request->merge(['additional_hours' => $request->input('hours_delta')]);
        }

        $request->validate([
            'additional_hours' => 'required|integer|min:1|max:168',
            'additional_fee' => 'nullable|numeric|min:0',
            'extension_subtotal' => 'nullable|numeric|min:0',
            'voucher_code' => 'nullable|string|max:50',
            'voucher_id' => 'nullable|integer',
            'adjustment_type' => 'nullable|string|in:increase,decrease,extend,reduce',
            'direction' => 'nullable|string|in:increase,decrease,extend,reduce',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
            'payment_method' => 'nullable|string|max:50',
            'payment_channel' => 'nullable|string|max:50',
            'cash_received' => 'nullable|numeric|min:0',
            'manager_pin' => 'nullable|string',
            'notes' => 'nullable|string|max:255',
            'idempotency_key' => 'nullable|string|max:64',
        ]);

        $rawDirection = strtolower((string) ($request->input('direction') ?? $request->input('adjustment_type') ?? 'extend'));
        if (in_array($rawDirection, ['decrease', 'reduce'], true) && ($request->filled('voucher_code') || $request->filled('voucher_id'))) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Voucher diskon hanya dapat digunakan untuk perpanjangan durasi sewa, bukan pengurangan durasi.'],
            ]);
        }

        $idempotencyKey = $request->idempotency_key ?? $request->header('X-Idempotency-Key');
        $contextBizId = app(\App\Tenancy\TenantContext::class)->getBusinessId()
            ?? $request->user()?->current_business_id
            ?? $request->user()?->business_id;

        return IdempotencyService::execute(
            $request,
            $contextBizId ? (int) $contextBizId : null,
            'booking.extend',
            function () use ($request, $id, $idempotencyKey, $contextBizId): JsonResponse {
                $result = $this->bookingService->extendBooking(
                    $id,
                    $request->all(),
                    $request->user(),
                    $contextBizId ? (int) $contextBizId : null,
                    $idempotencyKey,
                    $request->header('X-Branch-Id'),
                    $request->ip()
                );

                return response()->json($result['payload'], $result['status']);
            }
        );
    }

    /**
     * Adjust rental duration (increase or decrease) for primary device or specific add-on.
     */
    public function adjustDuration(Request $request, int $id): JsonResponse
    {
        if (!$request->filled('direction') && $request->filled('adjustment_type')) {
            $request->merge(['direction' => $request->input('adjustment_type')]);
        }
        if (!$request->filled('hours_delta') && $request->filled('additional_hours')) {
            $request->merge(['hours_delta' => $request->input('additional_hours')]);
        }

        $validated = $request->validate([
            'booking_item_id' => 'nullable|integer',
            'hours_delta' => 'required|integer|min:1|max:168',
            'direction' => 'required|string|in:increase,decrease,extend,reduce',
            'adjustment_type' => 'nullable|string|in:increase,decrease,extend,reduce',
            'voucher_code' => 'nullable|string|max:50',
            'voucher_id' => 'nullable|integer',
            'extension_subtotal' => 'nullable|numeric|min:0',
            'manager_pin' => 'nullable|string',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
            'payment_method' => 'nullable|string|max:50',
            'payment_channel' => 'nullable|string|max:50',
            'cash_received' => 'nullable|numeric|min:0',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:255',
            'current_end_at' => 'nullable|date',
            'additional_fee' => 'nullable|numeric|min:0',
            'idempotency_key' => 'nullable|string|max:64',
        ]);

        $normalizedDirection = in_array(strtolower($validated['direction']), ['increase', 'extend'], true)
            ? 'increase'
            : 'decrease';
        $validated['direction'] = $normalizedDirection;

        if ($normalizedDirection === 'decrease' && ($request->filled('voucher_code') || $request->filled('voucher_id'))) {
            throw ValidationException::withMessages([
                'voucher_code' => ['Voucher diskon hanya dapat digunakan untuk perpanjangan durasi sewa, bukan pengurangan durasi.'],
            ]);
        }

        $idempotencyKey = $validated['idempotency_key'] ?? $request->header('X-Idempotency-Key');
        $contextBizId = app(\App\Tenancy\TenantContext::class)->getBusinessId()
            ?? $request->user()?->current_business_id
            ?? $request->user()?->business_id;

        return IdempotencyService::execute(
            $request,
            $contextBizId ? (int) $contextBizId : null,
            'booking.adjust_duration',
            function () use ($request, $validated, $id, $idempotencyKey, $contextBizId): JsonResponse {
                $result = $this->bookingService->adjustBookingDuration(
                    $id,
                    $request->all(),
                    $validated,
                    $request->user(),
                    $contextBizId ? (int) $contextBizId : null,
                    $idempotencyKey,
                    $request->header('X-Branch-Id'),
                    $request->ip()
                );

                return response()->json($result['payload'], $result['status']);
            }
        );
    }

    /**
     * Process return inspection, enforce iCloud check, calculate penalty.
     */
    public function processReturn(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'returned_at' => 'nullable|date',
            'condition_grade' => 'required|in:A,B,C',
            'battery_health_final' => 'nullable|integer|min:0|max:100',
            'frp_cleared' => 'nullable|boolean',
            'account_removed' => 'nullable|boolean',
            'checklist_results' => 'required|array',
            'checklist_results.icloud_removed' => 'nullable|boolean',
            'checklist_results.account_quarantined' => 'nullable|boolean',
            'checklist_results.account_status' => 'nullable|string',
            'checklist_results.device_platform' => 'nullable|string',
            'checklist_results.frp_removed' => 'nullable|boolean',
            'checklist_results.google_account_removed' => 'nullable|boolean',
            'checklist_results.frp_cleared' => 'nullable|boolean',
            'checklist_results.account_removed' => 'nullable|boolean',
            'accessories_returned' => 'nullable|array',
            'damage_fee' => 'nullable|numeric|min:0',
            'late_fee' => 'nullable|numeric|min:0',
            'final_late_fee' => 'nullable|numeric|min:0',
            'late_fee_discount' => 'nullable|numeric|min:0',
            'waived_late_fee' => 'nullable|numeric|min:0',
            'late_fee_waive_reason' => 'nullable|string|max:500',
            'late_fee_waiver_reason' => 'nullable|string|max:500',
            'manager_pin' => 'nullable|string',
            'addons_returned' => 'nullable|boolean',
            'returned_addon_ids' => 'nullable|array',
            'returned_addon_ids.*' => 'integer',
            'penalty_payment_method_id' => 'nullable|exists:payment_methods,id',
            'cash_received' => 'nullable|numeric|min:0',
            'staff_notes' => 'nullable|string',
            'idempotency_key' => 'nullable|string|max:64',
        ]);

        $booking = Booking::with(['items.asset.model.category', 'items.assetModel', 'addonItems'])->findOrFail($id);

        $data = $request->all();
        if ($request->hasHeader('X-Idempotency-Key') && empty($data['idempotency_key'])) {
            $data['idempotency_key'] = $request->header('X-Idempotency-Key');
        }

        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId() ?? $booking->business_id;

        return IdempotencyService::execute(
            $request,
            $businessId ? (int) $businessId : null,
            "booking.return:{$booking->id}",
            function () use ($booking, $data, $request): JsonResponse {
                $inspection = $this->returnService->processReturn($booking, $data, $request->user());

                return response()->json([
                    'success' => true,
                    'message' => 'Pengembalian unit berhasil diproses dan unit dikembalikan ke status siap/perbaikan.',
                    'data' => $inspection,
                ]);
            }
        );
    }

    /**
     * Get available candidate replacement assets for a booking.
     */
    public function availableReplacements(Request $request, int $id): JsonResponse
    {
        $booking = Booking::with(['items.asset.model', 'affiliate'])->findOrFail($id);

        $currentAssetId = $request->query('asset_id') ? (int)$request->query('asset_id') : null;
        $data = $this->exchangeService->getAvailableReplacements($booking, $currentAssetId);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Process rental unit exchange.
     */
    public function exchange(Request $request, int $id): JsonResponse
    {
        if (!$request->filled('new_asset_id') && $request->filled('new_unit_id')) {
            $request->merge(['new_asset_id' => $request->input('new_unit_id')]);
        }

        $bizId = app(\App\Tenancy\TenantContext::class)->getBusinessId();
        $scopedAssetRule = \Illuminate\Validation\Rule::exists('assets', 'id')->where(function ($q) use ($bizId) {
            if ($bizId) {
                $q->where('business_id', $bizId);
            }
        });

        $request->validate([
            'old_asset_id' => ['required', 'integer', $scopedAssetRule],
            'new_asset_id' => ['required', 'integer', $scopedAssetRule],
            'reported_issue_category' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!RentalUnitExchange::isValidIssueCategory($value)) {
                        $fail('The selected reported issue category is invalid.');
                    }
                },
            ],
            'customer_complaint' => 'required|string',
            'staff_diagnosis' => 'nullable|string',
            'old_unit_condition_grade' => 'nullable|in:A,B,C',
            'icloud_signout_verified' => 'nullable|boolean',
            'old_asset_disposition' => 'nullable|in:maintenance,quarantine,ready',
            'fee_waived' => 'nullable|boolean',
            'waiver_reason' => 'nullable|string|max:255',
            'manager_pin' => 'nullable|string',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
            'payment_method' => 'nullable|string|max:50',
            'payment_channel' => 'nullable|string|max:50',
            'cash_received' => 'nullable|numeric|min:0',
            'paid_amount' => 'nullable|numeric|min:0',
            'amount_paid' => 'nullable|numeric|min:0',
            'payment_reference' => 'nullable|string|max:100',
            'external_reference' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'idempotency_key' => 'nullable|string|max:64',
        ]);

        $booking = Booking::with(['items.asset.model', 'affiliate'])->findOrFail($id);

        $payload = $request->all();
        $payload['reported_issue_category'] = RentalUnitExchange::normalizeIssueCategory(
            $request->input('reported_issue_category')
        );

        $idempotencyKey = $request->header('X-Idempotency-Key') ?? $request->input('idempotency_key');
        if (!empty($idempotencyKey)) {
            $payload['idempotency_key'] = (string) $idempotencyKey;
        }

        $businessId = app(\App\Tenancy\TenantContext::class)->getBusinessId() ?? $booking->business_id;

        return IdempotencyService::execute(
            $request,
            $businessId ? (int) $businessId : null,
            "booking.exchange:{$booking->id}",
            function () use ($booking, $payload, $request): JsonResponse {
                $result = $this->exchangeService->executeExchange($booking, $payload, $request->user());

                return response()->json($result);
            }
        );
    }

    /**
     * List ready physical units matching a scheduled booking's model & branch for check-in assignment.
     */
    public function availableUnits(Request $request, int $id): JsonResponse
    {
        $booking = Booking::with(['assetModel', 'assetUnit', 'items.asset.model'])->findOrFail($id);

        $startOverride = null;
        $endOverride = null;
        if ($request->boolean('start_now') || $request->filled('new_start_at')) {
            $startOverride = $request->filled('new_start_at')
                ? Carbon::parse($request->input('new_start_at'))
                : Carbon::now();
            $keepOriginalEndAt = $request->boolean('keep_original_end_at');
            if ($keepOriginalEndAt && $booking->end_at) {
                $endOverride = Carbon::parse($booking->end_at);
            } else {
                $durationHours = max(1, (int) ($booking->duration_hours ?: Carbon::parse($booking->start_at)->diffInHours(Carbon::parse($booking->end_at))));
                $endOverride = $startOverride->copy()->addHours($durationHours);
            }
        }

        $units = $this->availabilityService->getReadyPhysicalUnitsForBooking($booking, $startOverride, $endOverride);

        return response()->json([
            'success' => true,
            'data' => $units,
        ]);
    }

    /**
     * Check-in / Handover a scheduled booking (`booked` -> `rented`) and assign physical unit if floating.
     */
    public function checkIn(Request $request, int $id): JsonResponse
    {
        $bizId = app(\App\Tenancy\TenantContext::class)->getBusinessId();
        $scopedAssetRule = \Illuminate\Validation\Rule::exists('assets', 'id')->where(function ($q) use ($bizId) {
            if ($bizId) {
                $q->where('business_id', $bizId);
            }
        });

        $validated = $request->validate([
            'asset_unit_id' => ['nullable', 'integer', $scopedAssetRule],
            'asset_id' => ['nullable', 'integer', $scopedAssetRule],
            'collateral_type' => 'nullable|string|max:100',
            'collateral_type_id' => 'nullable|string|max:64',
            'collateral_type_name' => 'nullable|string|max:100',
            'collateral_storage_slot' => 'nullable|string|max:100',
            'collateral_detail' => 'nullable|string|max:150',
            'collateral_deposit_amount' => 'nullable|numeric|min:0',
            'start_now' => 'nullable|boolean',
            'keep_original_end_at' => 'nullable|boolean',
        ]);

        $booking = Booking::findOrFail($id);
        $updated = $this->bookingService->checkInBooking($booking, $validated, $request->user());
        $notice = $updated->getAttribute('late_pickup_notice');
        $endTimeModeApplied = $updated->getAttribute('end_time_mode_applied');

        return response()->json([
            'success' => true,
            'message' => $notice ?: 'Unit berhasil diserahkan dan sewa kini aktif.',
            'notice' => $notice,
            'end_time_mode_applied' => $endTimeModeApplied,
            'data' => $updated,
        ]);
    }

    /**
     * Reschedule a booked reservation to a new start time with conflict-safe availability validation.
     */
    public function reschedule(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'new_start_at' => 'required|date',
            'keep_original_end_at' => 'nullable|boolean',
        ]);

        $booking = Booking::findOrFail($id);
        $updated = $this->bookingService->rescheduleBooking(
            $booking,
            Carbon::parse($validated['new_start_at'])->utc(),
            (bool) ($validated['keep_original_end_at'] ?? false),
            $request->user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Jadwal booking berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    /**
     * Manually mark a scheduled booking as `no_show`.
     */
    public function markNoShow(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
            'dp_disposition' => 'nullable|string|in:forfeited,refunded',
            'manager_pin' => 'nullable|string',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
        ]);

        $booking = Booking::findOrFail($id);
        $updated = $this->bookingService->markNoShow(
            $booking,
            $request->user(),
            $validated['reason'] ?? null,
            false,
            $validated['dp_disposition'] ?? null,
            $validated['manager_pin'] ?? null,
            isset($validated['payment_method_id']) ? (int) $validated['payment_method_id'] : null
        );

        return response()->json([
            'success' => true,
            'message' => 'Booking telah ditandai sebagai No-Show dan slot unit dilepas.',
            'data' => $updated,
        ]);
    }

    /**
     * Cancel a scheduled booking (`booked` -> `cancelled`), release reserved inventory,
     * and optionally refund any paid DP with Manager PIN verification.
     */
    public function cancel(Request $request, int $booking): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:255',
            'refund_dp' => 'nullable|boolean',
            'refund_amount' => 'nullable|numeric|min:0',
            'refund_method' => 'nullable|string|max:50',
            'manager_pin' => 'nullable|string',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
        ]);

        $bookingModel = Booking::findOrFail($booking);
        $updated = $this->bookingService->cancelBooking(
            $bookingModel,
            $request->user(),
            $validated['reason'] ?? null,
            (bool) ($validated['refund_dp'] ?? false),
            $validated['manager_pin'] ?? null,
            isset($validated['payment_method_id']) ? (int) $validated['payment_method_id'] : null,
            isset($validated['refund_amount']) ? (float) $validated['refund_amount'] : null,
            $validated['refund_method'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil dibatalkan dan slot unit dilepas.',
            'data' => $updated,
        ]);
    }

    /**
     * Manually extend the pickup grace period / wait time for a scheduled or late booking.
     */
    public function extendGrace(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'additional_minutes' => 'nullable|integer|min:5|max:1440',
            'grace_expires_at' => 'nullable|date|after:now',
            'grace_extended_until' => 'nullable|date|after:now',
        ]);

        $booking = Booking::findOrFail($id);
        $rawGrace = $validated['grace_extended_until'] ?? $validated['grace_expires_at'] ?? null;
        $newGraceAt = !empty($rawGrace)
            ? Carbon::parse($rawGrace)->utc()
            : null;
        $updated = $this->bookingService->extendGracePeriod(
            $booking,
            $request->user(),
            isset($validated['additional_minutes']) ? (int) $validated['additional_minutes'] : null,
            $newGraceAt
        );

        return response()->json([
            'success' => true,
            'message' => 'Batas waktu ambil unit berhasil diperpanjang.',
            'data' => $updated,
        ]);
    }
}
