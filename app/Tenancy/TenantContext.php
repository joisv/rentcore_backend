<?php

namespace App\Tenancy;

use App\Models\Affiliate;
use App\Models\Business;
use App\Models\BusinessMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantContext
{
    protected ?Business $business = null;
    protected ?Affiliate $branch = null;
    protected ?BusinessMember $member = null;
    protected bool $isBranchRestricted = false;
    /** @var int[] */
    protected array $allowedBranchIds = [];

    /**
     * @param  int[]  $allowedBranchIds
     */
    public function set(
        Business $business,
        BusinessMember $member,
        ?Affiliate $branch = null,
        bool $isBranchRestricted = false,
        array $allowedBranchIds = []
    ): self {
        $this->business = $business;
        $this->member = $member;
        $this->branch = $branch;
        $this->isBranchRestricted = $isBranchRestricted;
        $this->allowedBranchIds = array_values(array_unique(array_map('intval', $allowedBranchIds)));
        return $this;
    }

    public function getBusiness(): ?Business
    {
        return $this->business;
    }

    public function getBusinessId(): ?int
    {
        return $this->business?->id;
    }

    public function getBranch(): ?Affiliate
    {
        return $this->branch;
    }

    public function getBranchId(): ?int
    {
        return $this->branch?->id;
    }

    public function getMember(): ?BusinessMember
    {
        return $this->member;
    }

    public function hasActiveBusiness(): bool
    {
        return $this->business !== null;
    }

    public function hasActiveBranch(): bool
    {
        return $this->branch !== null;
    }

    public function isBranchRestricted(): bool
    {
        return $this->isBranchRestricted && $this->branch !== null;
    }

    public function canAccessConsolidated(): bool
    {
        return !$this->isBranchRestricted;
    }

    /**
     * @return int[]
     */
    public function getAllowedBranchIds(): array
    {
        return $this->allowedBranchIds;
    }

    public function canAccessBranch(int $branchId): bool
    {
        if (!$this->isBranchRestricted) {
            return true;
        }

        if (!empty($this->allowedBranchIds)) {
            return in_array($branchId, $this->allowedBranchIds, true);
        }

        return $this->branch !== null && (int) $this->branch->id === $branchId;
    }

    /**
     * Resolve and authorize the branch scope for list/report endpoints.
     *
     * @return array{branch_id: int|null, all_branches: bool, error: JsonResponse|null}
     */
    public function resolveBranchScope(
        Request $request,
        ?int $businessId,
        bool $allowConsolidated = true,
        bool $requireSpecificBranch = false,
        bool $fallbackCentral = false,
        ?int $fallbackBranchId = null,
        bool $fallbackFirstBranch = false,
        int $invalidBranchStatus = 422,
        bool $fallbackSoleBranch = false
    ): array {
        $isAllBranches = $request->boolean('all_branches')
            || in_array((string) $request->get('branch_id'), ['all', '-1'], true)
            || in_array((string) $request->get('affiliate_id'), ['all', '-1'], true);

        if ($isAllBranches && !$allowConsolidated) {
            return $this->branchScopeError(403, 'BRANCH_ACCESS_DENIED', 'Akses cabang ditolak.');
        }

        $rawBranchId = $isAllBranches
            ? null
            : ($request->get('branch_id')
                ?? $request->get('affiliate_id')
                ?? $request->header('X-Branch-Id')
                ?? $this->getBranchId());

        $requestedBranchId = is_numeric($rawBranchId) && (int) $rawBranchId > 0
            ? (int) $rawBranchId
            : null;

        if ($requireSpecificBranch && ($isAllBranches || $requestedBranchId === null)) {
            return $this->branchScopeError(422, 'BRANCH_REQUIRED', 'Cabang aktif wajib dipilih.');
        }

        $targetBranchId = null;

        if ($this->isBranchRestricted()) {
            $allowed = $this->allowedBranchIds;
            if (empty($allowed) && $this->branch) {
                $allowed = [(int) $this->branch->id];
            }

            if ($requestedBranchId !== null && !in_array($requestedBranchId, $allowed, true)) {
                return $this->branchScopeError(403, 'BRANCH_ACCESS_DENIED', 'Akses cabang ditolak.');
            }

            $targetBranchId = $requestedBranchId ?? ($allowed[0] ?? null);
        } else {
            $targetBranchId = $requestedBranchId;

            if ($targetBranchId !== null && $businessId) {
                $exists = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                    ->where('id', $targetBranchId)
                    ->where('business_id', $businessId)
                    ->where('is_active', true)
                    ->exists();

                if (!$exists) {
                    return $this->branchScopeError($invalidBranchStatus, 'INVALID_BRANCH', 'Cabang tidak valid untuk bisnis rental ini.');
                }
            }

            if ($targetBranchId === null && !$isAllBranches) {
                $targetBranchId = $fallbackBranchId;

                // Unambiguous single-branch businesses auto-select their sole branch; multi-branch
                // businesses fail closed so an omitted header never silently exposes Cabang Pusat.
                if ($targetBranchId === null && $fallbackSoleBranch && $businessId) {
                    $activeBranchIds = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                        ->where('business_id', $businessId)
                        ->where('is_active', true)
                        ->limit(2)
                        ->pluck('id');

                    if ($activeBranchIds->count() === 1) {
                        $targetBranchId = (int) $activeBranchIds->first();
                    } elseif ($activeBranchIds->count() > 1) {
                        return $this->branchScopeError(
                            422,
                            'BRANCH_REQUIRED',
                            'Cabang aktif wajib dipilih atau sertakan all_branches=1 untuk tampilan gabungan.'
                        );
                    }
                }

                if ($targetBranchId === null && $fallbackCentral && $businessId) {
                    $targetBranchId = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                        ->where('business_id', $businessId)
                        ->where('is_active', true)
                        ->orderBy('is_central', 'desc')
                        ->value('id');
                }

                if ($targetBranchId === null && $fallbackFirstBranch && $businessId) {
                    $targetBranchId = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                        ->where('business_id', $businessId)
                        ->where('is_active', true)
                        ->value('id');
                }
            }
        }

        return [
            'branch_id' => $targetBranchId !== null ? (int) $targetBranchId : null,
            'all_branches' => $isAllBranches,
            'error' => null,
        ];
    }

    /**
     * @return array{branch_id: null, all_branches: bool, error: JsonResponse}
     */
    private function branchScopeError(int $status, string $code, string $message): array
    {
        return [
            'branch_id' => null,
            'all_branches' => false,
            'error' => response()->json([
                'success' => false,
                'message' => $message,
                'code' => $code,
            ], $status),
        ];
    }

    public function isOwner(): bool
    {
        return $this->member?->isOwner() ?? false;
    }

    public function isAdmin(): bool
    {
        return $this->member?->isAdmin() ?? false;
    }

    public function isStaff(): bool
    {
        return $this->member?->isStaff() ?? false;
    }
}
