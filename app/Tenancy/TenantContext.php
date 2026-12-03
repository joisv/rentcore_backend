<?php

namespace App\Tenancy;

use App\Models\Affiliate;
use App\Models\Business;
use App\Models\BusinessMember;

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
