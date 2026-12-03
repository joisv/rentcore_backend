<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetModel;
use App\Models\Booking;
use App\Models\PaymentTransaction;
use App\Services\TimezoneService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Retrieve counter KPI statistics and alert queues for the mobile home dashboard.
     * Respects multi-tenant franchise isolation.
     */
    public function kpi(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();
        $isSuperAdmin = $user && $user->isSuperAdmin();

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwner = $member ? $member->isOwner() : ($isSuperAdmin || ($user && $user->isPlatformAdmin()));
        $isStaff = $member ? $member->isStaff() : ($user && $user->isStaff());

        // Resolve requested branch from query parameter or header
        $isAllBranches = $request->boolean('all_branches') || $request->get('branch_id') === 'all' || $request->get('branch_id') === '-1';
        $rawHeaderBranch = $request->header('X-Branch-Id');
        $effectiveHeaderBranch = ($rawHeaderBranch !== null && $rawHeaderBranch !== '') ? $rawHeaderBranch : null;
        $rawBranchId = $isAllBranches ? null : ($request->get('branch_id') ?? $request->get('affiliate_id') ?? $effectiveHeaderBranch);
        $requestedBranchId = ($rawBranchId !== null && $rawBranchId !== '') ? (int)$rawBranchId : null;
        $targetBranchId = null;

        // Authorize branch scope
        if ($user && ($tenantContext->isBranchRestricted() || $isStaff || !$isOwner)) {
            if ($isAllBranches) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anda tidak berwenang melihat KPI konsolidasi seluruh cabang.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }

            $allowedBranches = $tenantContext->getAllowedBranchIds();
            if (empty($allowedBranches)) {
                $allowedBranches = $user->getBranchIdsForBusiness($businessId);
            }
            if (empty($allowedBranches) && $user->affiliate_id) {
                $allowedBranches = [(int)$user->affiliate_id];
            }

            if ($requestedBranchId !== null) {
                if (!in_array($requestedBranchId, $allowedBranches, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Akses cabang ditolak. Anda tidak berwenang melihat data cabang ini.',
                        'code' => 'BRANCH_ACCESS_DENIED',
                    ], 403);
                }
                $targetBranchId = $requestedBranchId;
            } else {
                $targetBranchId = !empty($allowedBranches) ? $allowedBranches[0] : ($user->affiliate_id ? (int)$user->affiliate_id : null);
            }
        } else {
            // Business Owner / Platform Admin: specific branch or consolidated (null)
            if ($requestedBranchId !== null) {
                if ($businessId) {
                    $branchValid = \App\Models\Affiliate::where('id', $requestedBranchId)
                        ->where('business_id', $businessId)
                        ->where('is_active', true)
                        ->exists();

                    if (!$branchValid) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Cabang tidak valid untuk bisnis rental ini.',
                            'code' => 'INVALID_BRANCH',
                        ], 422);
                    }
                }
                $targetBranchId = $requestedBranchId;
            } else {
                // If legacy user without business context
                if (!$businessId && $user && $user->affiliate_id && !$isSuperAdmin) {
                    $targetBranchId = (int)$user->affiliate_id;
                } else {
                    $targetBranchId = null; // Consolidated
                }
            }
        }

        $business = $businessId ? \App\Models\Business::find($businessId) : null;
        $tz = $business?->timezone ?? 'Asia/Jakarta';
        $bounds = TimezoneService::resolveQueryBounds(null, null, null, $tz);
        $todayStart = $bounds['start_utc'];
        $todayEnd = $bounds['end_utc'];
        $now = Carbon::now();

        // 1. Asset Inventory Breakdown (Scoped to target branch or consolidated)
        $assetQuery = Asset::query();
        if ($businessId) {
            $assetQuery->where('business_id', $businessId);
        }
        if ($targetBranchId !== null) {
            $assetQuery->where('affiliate_id', $targetBranchId);
        }

        $unitsTotal = (clone $assetQuery)->whereNotIn('status', ['retired', 'lost'])->count();
        $unitsReady = (clone $assetQuery)->where('status', 'ready')->count();
        $unitsRented = (clone $assetQuery)->where('status', 'rented')->count();
        $unitsMaintenance = (clone $assetQuery)->where('status', 'maintenance')->count();
        $unitsInTransit = (clone $assetQuery)->where('status', 'in_transit')->count();
        $utilizationRate = $unitsTotal > 0 ? round(($unitsRented / $unitsTotal) * 100, 1) : 0.0;
        $modelsTotal = AssetModel::query()
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->where('is_active', true)
            ->count();

        // 2. Operational Bookings Metrics (Scoped to target branch or consolidated)
        $bookingQuery = Booking::query();
        if ($businessId) {
            $bookingQuery->where('business_id', $businessId);
        }
        if ($targetBranchId !== null) {
            $bookingQuery->where('affiliate_id', $targetBranchId);
        }

        $dueToday = (clone $bookingQuery)->where('status', 'rented')
            ->whereBetween('end_at', [$todayStart, $todayEnd])
            ->count();

        $todayRentalsCreated = (clone $bookingQuery)->whereBetween('created_at', [$todayStart, $todayEnd])->count();
        $pendingPickupCount = (clone $bookingQuery)->whereIn('status', ['booked', 'reserved', 'confirmed'])->count();
        $activeRentals = $unitsRented;

        $overdueBookings = (clone $bookingQuery)->with(['customer', 'items.asset.model'])
            ->where('status', 'rented')
            ->where('end_at', '<', $now)
            ->orderBy('end_at', 'asc')
            ->get();

        $overdueCount = $overdueBookings->count();

        // Format overdue alerts with calculated late duration and running fee
        $overdueList = $overdueBookings->map(function ($booking) use ($now) {
            $endAt = Carbon::parse($booking->end_at);
            $lateMinutes = $endAt->diffInMinutes($now);
            $hours = intdiv($lateMinutes, 60);
            $mins = $lateMinutes % 60;

            // Penalty running: 60-min tolerance
            $billableHours = max(0, (int)ceil(($lateMinutes - 60) / 60));
            $runningFee = $billableHours * 15000;

            $firstItem = $booking->items->first();
            $unitName = $firstItem?->asset?->model?->name ?? ($firstItem?->asset?->asset_code ?? 'Unit Gadget');

            return [
                'booking_id' => $booking->id,
                'booking_code' => $booking->booking_code,
                'customer_name' => $booking->customer?->name ?? 'Pelanggan Umum',
                'customer_phone' => $booking->customer?->phone ?? '-',
                'unit_name' => $unitName,
                'unit_image_url' => $firstItem?->asset?->model?->image_url,
                'late_duration_text' => sprintf('%02d jam %02d mnt', $hours, $mins),
                'late_minutes' => $lateMinutes,
                'running_penalty' => $runningFee,
                'end_at' => $endAt->format('d M Y, H:i'),
                'collateral_type' => $booking->collateral_type,
                'collateral_type_id' => $booking->collateral_type_id,
                'collateral_type_name' => $booking->collateral_type_name,
                'collateral_storage_slot' => $booking->collateral_storage_slot,
                'collateral_deposit_amount' => $booking->collateral_deposit_amount,
            ];
        });

        // 3. Imminent Returns (within next 4 hours)
        $imminentReturns = (clone $bookingQuery)->with(['customer', 'items.asset.model'])
            ->where('status', 'rented')
            ->whereBetween('end_at', [$now, (clone $now)->addHours(4)])
            ->orderBy('end_at', 'asc')
            ->limit(5)
            ->get()
            ->map(function ($booking) {
                $firstItem = $booking->items->first();
                $unitName = $firstItem?->asset?->model?->name ?? ($firstItem?->asset?->asset_code ?? 'Unit Gadget');
                $expectedReturn = $booking->end_at ? Carbon::parse($booking->end_at)->format('H:i \W\I\B') : '-';

                return [
                    'booking_id' => $booking->id,
                    'booking_code' => $booking->booking_code,
                    'customer_name' => $booking->customer?->name ?? 'Pelanggan Umum',
                    'customer_phone' => $booking->customer?->phone ?? '-',
                    'unit_name' => $unitName,
                    'unit_image_url' => $firstItem?->asset?->model?->image_url,
                    'expected_return_at' => $expectedReturn,
                    'collateral_type' => $booking->collateral_type,
                    'collateral_type_id' => $booking->collateral_type_id,
                    'collateral_type_name' => $booking->collateral_type_name,
                    'collateral_storage_slot' => $booking->collateral_storage_slot,
                    'collateral_deposit_amount' => $booking->collateral_deposit_amount,
                ];
            });

        // 4. Financial Summary Today (Scoped by original transaction branch, excluding void, accounting for refunds)
        $paymentQuery = PaymentTransaction::whereBetween('payment_transactions.transacted_at', [$todayStart, $todayEnd])
            ->where(function ($q) {
                $q->whereNull('payment_transactions.status')->orWhere('payment_transactions.status', '!=', 'void');
            });

        if ($businessId) {
            $paymentQuery->where(function ($q) use ($businessId) {
                $q->where('payment_transactions.business_id', $businessId)
                  ->orWhereHas('booking', fn($bq) => $bq->where('business_id', $businessId));
            });
        }
        if ($targetBranchId !== null) {
            $paymentQuery->where(function ($q) use ($targetBranchId) {
                $q->where('payment_transactions.branch_id', $targetBranchId)
                  ->orWhere(function ($fallbackQ) use ($targetBranchId) {
                      $fallbackQ->whereNull('payment_transactions.branch_id')
                                ->whereHas('booking', fn($bq) => $bq->where('affiliate_id', $targetBranchId));
                  });
            });
        }

        // Exclude refundable security deposits & deposit refunds from net daily revenue while preserving physical cash drawer tracking
        $financialSummary = (clone $paymentQuery)
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN payment_transactions.type NOT IN ('refund', 'deposit', 'deposit_refund') AND (payment_transactions.direction IS NULL OR payment_transactions.direction != 'outflow') THEN payment_transactions.amount ELSE 0 END), 0) as inflow,
                COALESCE(SUM(CASE WHEN payment_transactions.type != 'deposit_refund' AND (payment_transactions.type = 'refund' OR payment_transactions.direction = 'outflow') THEN payment_transactions.amount ELSE 0 END), 0) as outflow
            ")
            ->first();

        $inflow = (float)($financialSummary->inflow ?? 0);
        $outflow = (float)($financialSummary->outflow ?? 0);
        $todayRevenue = max(0.00, $inflow - $outflow);
        $todayTransactionsCount = (int)($financialSummary->total_count ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'branch_id' => $targetBranchId,
                'is_consolidated' => $targetBranchId === null,
                'kpi' => [
                    // Inventory overview
                    'models_total' => $modelsTotal,
                    'total_models' => $modelsTotal,
                    'units_total' => $unitsTotal,
                    'total_units' => $unitsTotal,
                    'total_units_count' => $unitsTotal,
                    'total_assets' => $unitsTotal,
                    'has_physical_units' => $unitsTotal > 0,
                    'units_ready' => $unitsReady,
                    'units_rented' => $unitsRented,
                    'units_maintenance' => $unitsMaintenance,
                    'units_in_transit' => $unitsInTransit,
                    'utilization_rate' => $utilizationRate,
                    // Operational metrics
                    'active_rentals' => $activeRentals,
                    'pending_pickup_count' => $pendingPickupCount,
                    'due_today' => $dueToday,
                    'due_today_count' => $dueToday,
                    'overdue' => $overdueCount,
                    'overdue_count' => $overdueCount,
                    'today_rentals_created' => $todayRentalsCreated,
                    // Financial summary
                    'today_revenue' => $todayRevenue,
                    'today_transactions_count' => $todayTransactionsCount,
                ],
                'overdue_alerts' => $overdueList,
                'imminent_returns' => $imminentReturns,
            ],
        ]);
    }
}
