<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\TimezoneService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    /**
     * Retrieve paginated immutable audit logs for the active business.
     * Accessible exclusively by Store Owner or Platform Super-Admin.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId() ?? (int)$request->header('X-Business-Id');
        $isSuperAdmin = $user && ($user->isSuperAdmin() || $user->isPlatformAdmin());

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwner = $member ? $member->isOwner() : $isSuperAdmin;

        if (!$isOwner) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Business Owner atau Super Admin yang berwenang memeriksa riwayat audit log keamanan sistem.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $query = AuditLog::with([
            'user:id,name,email,role',
            'affiliate:id,code,name,city',
        ]);

        if ($businessId) {
            $query->where('business_id', $businessId);
        }

        // Branch filter (respect explicit query param or active X-Branch-Id unless all_branches=1)
        if ($request->filled('branch_id') || $request->filled('affiliate_id')) {
            $branchId = $request->get('branch_id') ?? $request->get('affiliate_id');
            if ($branchId !== 'all' && $branchId !== '-1') {
                $query->where('affiliate_id', (int)$branchId);
            }
        } elseif (!$request->boolean('all_branches') && $tenantContext->hasActiveBranch()) {
            $query->where('affiliate_id', (int) $tenantContext->getBranchId());
        }

        // Action filter
        if ($request->filled('action')) {
            $query->where('action', 'like', '%' . $request->get('action') . '%');
        }

        // Entity type filter
        if ($request->filled('entity_type')) {
            $query->where('entity_type', $request->get('entity_type'));
        }

        // User filter
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->get('user_id'));
        }

        // Date range filter (business-local day boundaries)
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $timezone = $businessId ? (\App\Models\Business::find($businessId)?->timezone ?? 'Asia/Jakarta') : 'Asia/Jakarta';
            $bounds = TimezoneService::resolveQueryBounds(
                $request->get('start_date'),
                $request->get('end_date'),
                null,
                $timezone
            );
            $query->whereBetween('created_at', [$bounds['start_utc'], $bounds['end_utc']]);
        } elseif ($request->filled('date')) {
            $timezone = $businessId ? (\App\Models\Business::find($businessId)?->timezone ?? 'Asia/Jakarta') : 'Asia/Jakarta';
            $bounds = TimezoneService::resolveQueryBounds(null, null, $request->get('date'), $timezone);
            $query->whereBetween('created_at', [$bounds['start_utc'], $bounds['end_utc']]);
        }

        // Free text search across action, entity_id, or IP
        if ($request->filled('search')) {
            $search = trim($request->get('search'));
            $query->where(function ($q) use ($search) {
                $q->where('action', 'like', "%{$search}%")
                  ->orWhere('entity_id', 'like', "%{$search}%")
                  ->orWhere('ip_address', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        $perPage = max(1, min(50, (int) $request->get('per_page', 25)));
        $logs = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }
}
