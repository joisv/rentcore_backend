<?php

namespace App\Http\Resources;

use App\Models\BusinessMember;
use App\Models\StaffResignationRequest;
use App\Models\User;
use Illuminate\Support\Collection;

class BusinessMembershipResource
{
    /**
     * Load and serialize all active business memberships for a user.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function forUser(User $user, bool $includeOperationalPolicies = false): Collection
    {
        $memberships = BusinessMember::with(['business', 'branchMembers', 'user'])
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get();

        $latestResignations = StaffResignationRequest::latestByBusinessForUser(
            $user->id,
            $memberships->pluck('business_id')->all()
        );

        return $memberships->map(fn (BusinessMember $membership) => self::serializeMembership(
            $membership,
            $latestResignations[$membership->business->id] ?? null,
            $includeOperationalPolicies
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public static function serializeMembership(
        BusinessMember $membership,
        ?StaffResignationRequest $latestResign = null,
        bool $includeOperationalPolicies = false
    ): array {
        $biz = $membership->business;

        $payload = [
            'id' => $biz->id,
            'uuid' => $biz->uuid,
            'name' => $biz->name,
            'slogan' => $biz->slogan,
            'slug' => $biz->slug,
            'phone' => $biz->phone,
            'address' => $biz->address,
            'city' => $biz->city,
            'currency' => $biz->currency,
            'payment_methods_config' => $biz->payment_methods_config,
            'qris_raw_payload' => $biz->qris_raw_payload,
            'qris_image_url' => $biz->getQrisImageUrl(),
            'is_dynamic_qris_enabled' => (bool) ($biz->is_dynamic_qris_enabled ?? false),
            'business_categories' => $biz->business_categories ?? [],
            'branch_structure' => $biz->branch_structure ?? 'single_location',
            'has_completed_onboarding' => (bool) ($biz->has_completed_onboarding ?? false),
        ];

        if ($includeOperationalPolicies) {
            $returnGrace = $biz->return_grace_period_minutes !== null ? (int) $biz->return_grace_period_minutes : 15;
            $roundingMode = $biz->late_fee_rounding_mode ?: 'hourly_ceil';
            $capDaily = $biz->cap_late_fee_at_daily_rate !== null ? (bool) $biz->cap_late_fee_at_daily_rate : true;
            $defaultLateFee = $biz->default_hourly_late_fee !== null ? (float) $biz->default_hourly_late_fee : 0.0;

            $payload += [
                'booking_grace_period_minutes' => (int) ($biz->booking_grace_period_minutes ?? 60),
                'auto_expire_unpaid_booking' => $biz->auto_expire_unpaid_booking !== null ? (bool) $biz->auto_expire_unpaid_booking : true,
                'auto_expire_paid_booking' => $biz->auto_expire_paid_booking !== null ? (bool) $biz->auto_expire_paid_booking : false,
                'late_pickup_end_time_mode' => $biz->late_pickup_end_time_mode ?: 'keep_original_end',
                'return_grace_period_minutes' => $returnGrace,
                'late_fee_grace_minutes' => $returnGrace,
                'late_fee_grace_mode' => $biz->late_fee_grace_mode ?: 'forfeit',
                'late_fee_rounding_mode' => $roundingMode,
                'late_fee_rounding' => $roundingMode,
                'cap_late_fee_at_daily_rate' => $capDaily,
                'late_fee_cap_daily' => $capDaily,
                'default_hourly_late_fee' => $defaultLateFee,
                'late_fee_default_rate' => $defaultLateFee,
                'late_fee_default_type' => $biz->late_fee_default_type ?: 'fixed',
                'late_fee_addon_policy' => $biz->late_fee_addon_policy ?: 'follow_main_unit',
                'allow_cashier_late_fee_waiver' => $biz->allow_cashier_late_fee_waiver !== null ? (bool) $biz->allow_cashier_late_fee_waiver : true,
            ];
        }

        $payload += [
            'enable_collateral' => $biz->isCollateralEnabled(),
            'require_collateral' => $biz->isCollateralRequired(),
            'collateral_types' => $biz->getResolvedCollateralTypes(),
            'branch_unit_registration_policy' => $biz->getBranchUnitRegistrationPolicy(),
            'role' => $membership->role,
        ];

        if ($includeOperationalPolicies) {
            $payload['joined_at'] = $membership->joined_at;
        }

        $payload += [
            'resign_status' => $latestResign?->status,
            'resign_reason' => $latestResign?->reason,
            'resign_rejection_reason' => $latestResign?->decision_notes,
            'resign_requested_at' => $latestResign?->created_at,
            // Only branches this member is authorized for (central first).
            'branches' => $membership->serializeAccessibleBranches(),
        ];

        return $payload;
    }
}
