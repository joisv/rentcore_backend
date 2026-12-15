<?php

namespace App\Http\Middleware;

use App\Models\Affiliate;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantContextMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return $next($request);
        }

        $businessId = $request->header('X-Business-Id') ?? $request->get('business_id');

        // Platform Admin bypass if explicitly accessing platform endpoints without business scope
        if ($user->isPlatformAdmin() && empty($businessId)) {
            return $next($request);
        }

        // Auto-resolve business ID if not explicitly specified
        if (empty($businessId)) {
            $candidateBranchId = $request->header('X-Branch-Id') 
                ?? $request->get('branch_id') 
                ?? ($request->isMethod('GET') ? $request->get('affiliate_id') : null)
                ?? $user->affiliate_id;

            if ($candidateBranchId) {
                $branchRec = Affiliate::withoutGlobalScopes()->find($candidateBranchId);
                if ($branchRec && $branchRec->business_id) {
                    $businessId = $branchRec->business_id;
                }
            }
        }

        // Auto-resolve if only 1 active business and no header specified
        if (empty($businessId)) {
            $userMemberships = BusinessMember::where('user_id', $user->id)
                ->where('is_active', true)
                ->get();

            if ($userMemberships->count() === 1) {
                $businessId = $userMemberships->first()->business_id;
            } elseif ($userMemberships->isEmpty()) {
                if ($user->isSuperAdmin()) {
                    return $next($request);
                }

                if ($user->affiliate_id) {
                    $legacyAffiliate = Affiliate::withoutGlobalScopes()->find($user->affiliate_id);
                    if ($legacyAffiliate && $legacyAffiliate->business_id) {
                        $businessId = $legacyAffiliate->business_id;
                    } else {
                        return response()->json([
                            'success' => false,
                            'message' => 'Cabang akun Anda tidak terhubung dengan bisnis rental yang valid.',
                            'code' => 'NO_BUSINESS_MEMBERSHIP',
                        ], 403);
                    }
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda belum terdaftar dalam bisnis rental manapun. Silakan buat bisnis baru terlebih dahulu.',
                        'code' => 'NO_BUSINESS_MEMBERSHIP',
                    ], 403);
                }
            } else {
                // User has multiple businesses but none specified
                return response()->json([
                    'success' => false,
                    'message' => 'Silakan pilih bisnis terlebih dahulu (sertakan header X-Business-Id).',
                    'code' => 'BUSINESS_SELECTION_REQUIRED',
                ], 400);
            }
        }

        // Verify user membership in the requested business
        $member = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        $hasInactiveMembership = !$member && BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', false)
            ->exists();

        // Never fall back to legacy users.affiliate_id if the user has a deactivated membership for this business
        $legacyAffiliateMatches = !$hasInactiveMembership
            && $user->affiliate_id
            && Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                ->where('id', $user->affiliate_id)
                ->where('business_id', $businessId)
                ->exists();

        if (!$member && !$user->isPlatformAdmin() && !$user->isSuperAdmin() && !$legacyAffiliateMatches) {
            return response()->json([
                'success' => false,
                'message' => 'Akses bisnis ditolak. Anda bukan anggota aktif dari bisnis rental ini.',
                'code' => 'BUSINESS_ACCESS_DENIED',
            ], 403);
        }

        $business = Business::where('id', $businessId)->where('is_active', true)->first();

        if (!$business) {
            return response()->json([
                'success' => false,
                'message' => 'Bisnis rental tidak ditemukan atau telah dinonaktifkan.',
                'code' => 'BUSINESS_NOT_FOUND',
            ], 404);
        }

        // Resolve branch context (affiliate)
        $isAllBranches = $request->boolean('all_branches')
            || in_array((string) $request->get('branch_id'), ['all', '-1'], true);
        $rawHeaderBranch = $request->header('X-Branch-Id');
        $trimmedHeaderBranch = $rawHeaderBranch !== null ? trim((string) $rawHeaderBranch) : '';
        $hasHeaderBranch = $trimmedHeaderBranch !== '' && !in_array(strtolower($trimmedHeaderBranch), ['null', 'all', '-1'], true);

        // Determine branch restriction & allowed branches for non-owners
        $isBranchRestricted = false;
        $allowedBranches = [];
        $isSuperOrPlatform = $user->isPlatformAdmin() || $user->isSuperAdmin();

        if ($member && !$member->isOwner() && !$isSuperOrPlatform) {
            $assigned = $member->branchMembers()
                ->whereHas('branch', fn ($bq) => $bq->withoutGlobalScopes()->where('business_id', $business->id))
                ->pluck('affiliate_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if (empty($assigned) && $user->affiliate_id && $legacyAffiliateMatches) {
                $assigned = [(int) $user->affiliate_id];
            }

            if ($member->isStaff()) {
                if (empty($assigned)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Akses cabang ditolak. Akun staf Anda belum ditugaskan ke cabang manapun oleh Owner.',
                        'code' => 'NO_BRANCH_ASSIGNMENT',
                    ], 403);
                }
                $isBranchRestricted = true;
                $allowedBranches = $assigned;
            } elseif (!empty($assigned)) {
                // Branch-assigned admin is restricted strictly to their assigned branch(es)
                $isBranchRestricted = true;
                $allowedBranches = $assigned;
            }
        } elseif (!$member && $legacyAffiliateMatches && !$isSuperOrPlatform && $user->role !== 'owner') {
            $isBranchRestricted = true;
            $allowedBranches = [(int) $user->affiliate_id];
        }

        // Strict X-Branch-Id header validation: any non-null X-Branch-Id MUST belong to active business
        // AND be permitted for the authenticated user (even when all_branches=1 is also passed).
        $headerBranchModel = null;
        if ($hasHeaderBranch) {
            if (!ctype_digit($trimmedHeaderBranch) || (int) $trimmedHeaderBranch <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Header X-Branch-Id tidak valid.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }

            $headerBranchId = (int) $trimmedHeaderBranch;
            $headerBranchModel = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                ->where('id', $headerBranchId)
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->first();

            if (!$headerBranchModel) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Cabang tidak ditemukan dalam bisnis rental ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }

            if ($isBranchRestricted && !in_array($headerBranchId, $allowedBranches, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anda tidak ditugaskan di cabang ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        // Validate explicit branch_id (and GET affiliate_id) params for branch-restricted users
        // (except /transfers/recipients where branch_id specifies the destination branch to look up recipients).
        $rawParamBranch = $request->input('branch_id');
        $trimmedParamBranch = ($rawParamBranch !== null && !is_array($rawParamBranch)) ? trim((string) $rawParamBranch) : '';
        $hasNumericParamBranch = $trimmedParamBranch !== '' && ctype_digit($trimmedParamBranch) && (int) $trimmedParamBranch > 0;
        $isTransferRecipientsLookup = $request->isMethod('GET') && str_ends_with($request->path(), 'transfers/recipients');

        $rawGetAffiliate = $request->isMethod('GET') ? $request->query('affiliate_id') : null;
        $trimmedGetAffiliate = ($rawGetAffiliate !== null && !is_array($rawGetAffiliate)) ? trim((string) $rawGetAffiliate) : '';
        $hasNumericGetAffiliate = $trimmedGetAffiliate !== '' && ctype_digit($trimmedGetAffiliate) && (int) $trimmedGetAffiliate > 0;

        $explicitParamBranchId = ($hasNumericParamBranch && !$isTransferRecipientsLookup)
            ? (int) $trimmedParamBranch
            : ($hasNumericGetAffiliate ? (int) $trimmedGetAffiliate : null);

        if ($isBranchRestricted && $explicitParamBranchId !== null) {
            if (!in_array($explicitParamBranchId, $allowedBranches, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anda tidak ditugaskan di cabang ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        // Resolve effective branch model for TenantContext (matching resolveBranchScope precedence:
        // explicit valid branch_id/affiliate_id param overrides X-Branch-Id header).
        $branch = null;
        if ($isBranchRestricted) {
            $resolvedBranchId = $explicitParamBranchId
                ?? $headerBranchModel?->id
                ?? $allowedBranches[0];

            $branch = ($headerBranchModel && (int) $headerBranchModel->id === (int) $resolvedBranchId)
                ? $headerBranchModel
                : Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                    ->where('id', $resolvedBranchId)
                    ->where('business_id', $business->id)
                    ->where('is_active', true)
                    ->first();

            if (!$branch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cabang yang ditugaskan tidak ditemukan atau tidak aktif.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        } elseif (!$isAllBranches) {
            if ($explicitParamBranchId !== null) {
                $branch = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                    ->where('id', $explicitParamBranchId)
                    ->where('business_id', $business->id)
                    ->where('is_active', true)
                    ->first();
            }

            if (!$branch && $headerBranchModel) {
                $branch = $headerBranchModel;
            }
        }

        $effectiveMember = $member ?? new BusinessMember([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => ($legacyAffiliateMatches && !$isSuperOrPlatform)
                ? ($user->role === 'owner' ? 'owner' : 'staff')
                : 'owner',
        ]);

        // Bind to TenantContext singleton
        app(TenantContext::class)->set($business, $effectiveMember, $branch, $isBranchRestricted, $allowedBranches);

        return $next($request);
    }
}
