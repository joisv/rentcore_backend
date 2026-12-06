<?php

namespace Tests\Concerns;

use App\Models\Affiliate;
use App\Models\BranchMember;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CashDrawerShift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait CreatesTenantTestContext
{
    protected function attachMemberToBusiness(
        Business $business,
        Affiliate $branch,
        User $user,
        string $role = 'staff'
    ): BusinessMember {
        if (!$branch->business_id) {
            $branch->update(['business_id' => $business->id]);
        }

        $user->update(['affiliate_id' => $branch->id]);

        $member = BusinessMember::firstOrCreate(
            ['business_id' => $business->id, 'user_id' => $user->id],
            ['role' => $role, 'is_active' => true]
        );

        BranchMember::firstOrCreate([
            'business_member_id' => $member->id,
            'affiliate_id' => $branch->id,
        ]);

        return $member;
    }

    /**
     * Adopt a legacy affiliate/user fixture into a real business + membership.
     */
    protected function provisionTenantFor(Affiliate $branch, User $user, string $role = 'staff'): Business
    {
        $business = $branch->business_id
            ? Business::findOrFail($branch->business_id)
            : Business::create([
                'name' => 'Test Rental ' . Str::upper(Str::random(6)),
                'slug' => 'test-rental-' . Str::lower(Str::random(10)),
                'owner_id' => $user->id,
                'is_active' => true,
            ]);

        if (!$branch->business_id) {
            $branch->update(['business_id' => $business->id]);
        }

        $this->attachMemberToBusiness($business, $branch, $user, $role);

        return $business;
    }

    protected function openShiftFor(
        Business $business,
        Affiliate $branch,
        User $user,
        array $overrides = []
    ): CashDrawerShift {
        return CashDrawerShift::create(array_merge([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'opened_by' => $user->id,
            'shift_number' => 'SHF-TEST-' . Str::upper(Str::random(10)),
            'opening_cash_float' => 1000000.00,
            'status' => 'open',
            'opened_at' => Carbon::now()->subHour(),
        ], $overrides));
    }
}
