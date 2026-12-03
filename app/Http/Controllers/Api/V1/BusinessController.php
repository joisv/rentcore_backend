<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BranchMember;
use App\Models\CashDrawerShift;
use App\Models\StaffResignationRequest;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BusinessPresetService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BusinessController extends Controller
{
    /**
     * List all rental businesses the authenticated user belongs to.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $memberships = BusinessMember::with(['business.branches'])
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get();

        $latestResignations = StaffResignationRequest::latestByBusinessForUser(
            $user->id,
            $memberships->pluck('business_id')->all()
        );

        $businesses = $memberships->map(function ($membership) use ($latestResignations) {
            $biz = $membership->business;
            $latestResign = $latestResignations[$biz->id] ?? null;
            return [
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
                'booking_grace_period_minutes' => (int) ($biz->booking_grace_period_minutes ?? 60),
                'auto_expire_unpaid_booking' => $biz->auto_expire_unpaid_booking !== null ? (bool) $biz->auto_expire_unpaid_booking : true,
                'auto_expire_paid_booking' => $biz->auto_expire_paid_booking !== null ? (bool) $biz->auto_expire_paid_booking : false,
                'late_pickup_end_time_mode' => $biz->late_pickup_end_time_mode ?: 'keep_original_end',
                'return_grace_period_minutes' => $biz->return_grace_period_minutes !== null ? (int) $biz->return_grace_period_minutes : 15,
                'late_fee_grace_minutes' => $biz->return_grace_period_minutes !== null ? (int) $biz->return_grace_period_minutes : 15,
                'late_fee_grace_mode' => $biz->late_fee_grace_mode ?: 'forfeit',
                'late_fee_rounding_mode' => $biz->late_fee_rounding_mode ?: 'hourly_ceil',
                'late_fee_rounding' => $biz->late_fee_rounding_mode ?: 'hourly_ceil',
                'cap_late_fee_at_daily_rate' => $biz->cap_late_fee_at_daily_rate !== null ? (bool) $biz->cap_late_fee_at_daily_rate : true,
                'late_fee_cap_daily' => $biz->cap_late_fee_at_daily_rate !== null ? (bool) $biz->cap_late_fee_at_daily_rate : true,
                'default_hourly_late_fee' => $biz->default_hourly_late_fee !== null ? (float) $biz->default_hourly_late_fee : 0.0,
                'late_fee_default_rate' => $biz->default_hourly_late_fee !== null ? (float) $biz->default_hourly_late_fee : 0.0,
                'late_fee_default_type' => $biz->late_fee_default_type ?: 'fixed',
                'late_fee_addon_policy' => $biz->late_fee_addon_policy ?: 'follow_main_unit',
                'allow_cashier_late_fee_waiver' => $biz->allow_cashier_late_fee_waiver !== null ? (bool) $biz->allow_cashier_late_fee_waiver : true,
                'enable_collateral' => $biz->isCollateralEnabled(),
                'require_collateral' => $biz->isCollateralRequired(),
                'collateral_types' => $biz->getResolvedCollateralTypes(),
                'branch_unit_registration_policy' => $biz->getBranchUnitRegistrationPolicy(),
                'role' => $membership->role,
                'joined_at' => $membership->joined_at,
                'resign_status' => $latestResign?->status,
                'resign_reason' => $latestResign?->reason,
                'resign_rejection_reason' => $latestResign?->decision_notes,
                'resign_requested_at' => $latestResign?->created_at,
                // Only branches this member is authorized for (central first). Prevents the
                // client from defaulting to a branch the tenant middleware will reject.
                'branches' => $membership->serializeAccessibleBranches(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $businesses,
        ]);
    }

    /**
     * Register a new rental business (Onboarding).
     * The authenticated user becomes the Owner.
     */
    public function store(Request $request): JsonResponse
    {
        $allowedPresetsRule = 'nullable|string|in:' . implode(',', BusinessPresetService::allowedPresetKeys());

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'currency' => 'nullable|string|max:10',
            'niche_preset' => $allowedPresetsRule,
            'preset' => $allowedPresetsRule,
            'business_type' => $allowedPresetsRule,
            'business_categories' => 'nullable|array',
            'business_categories.*' => 'string|max:50',
            'branch_structure' => 'nullable|string|in:single_location,multi_branch,single_scalable',
            'initial_branch_name' => 'nullable|string|max:150',
            'initial_branch_code' => 'nullable|string|max:10',
            'pending_business_id' => 'nullable|integer|exists:businesses,id',
        ]);

        $user = $request->user();
        $rawPreset = $validated['niche_preset']
            ?? $validated['preset']
            ?? $validated['business_type']
            ?? null;
        $nichePreset = BusinessPresetService::normalizePresetKey($rawPreset) ?? $rawPreset;
        $resolvedCategories = BusinessPresetService::resolveBusinessCategories(
            $nichePreset,
            $validated['business_categories'] ?? null
        );

        // Only reuse an explicitly referenced pending business that belongs to this user,
        // has not completed onboarding, and has zero branches and zero bookings.
        $existingBusiness = null;
        if (!empty($validated['pending_business_id'])) {
            $candidate = Business::where('id', $validated['pending_business_id'])
                ->where('owner_id', $user->id)
                ->where('has_completed_onboarding', false)
                ->first();

            if ($candidate
                && !$candidate->branches()->withoutGlobalScopes()->exists()
                && !$candidate->bookings()->withoutGlobalScopes()->exists()
            ) {
                $existingBusiness = $candidate;
            }
        }

        $baseSlug = Str::slug($validated['name']) ?: 'bisnis';
        $uniqueSlug = $baseSlug;
        $slugCounter = 1;
        while (Business::where('slug', $uniqueSlug)
            ->when($existingBusiness, fn($q) => $q->where('id', '!=', $existingBusiness->id))
            ->exists()
        ) {
            $uniqueSlug = $baseSlug . '-' . $slugCounter++;
        }

        if ($existingBusiness) {
            $existingBusiness->update(array_filter([
                'name' => $validated['name'],
                'slug' => $uniqueSlug,
                'phone' => $validated['phone'] ?? $existingBusiness->phone,
                'email' => $validated['email'] ?? $existingBusiness->email,
                'address' => $validated['address'] ?? $existingBusiness->address,
                'city' => $validated['city'] ?? $existingBusiness->city,
                'business_categories' => $resolvedCategories ?? $existingBusiness->business_categories,
                'branch_structure' => $validated['branch_structure'] ?? $existingBusiness->branch_structure ?? 'single_location',
                'booking_grace_period_minutes' => $existingBusiness->booking_grace_period_minutes ?? 60,
                'return_grace_period_minutes' => $existingBusiness->return_grace_period_minutes ?? 15,
                'has_completed_onboarding' => true,
            ], fn($v) => $v !== null));

            BusinessPresetService::seedStarterCategories($existingBusiness->id, $nichePreset);

            return response()->json([
                'success' => true,
                'message' => 'Bisnis rental berhasil diperbarui.',
                'data' => $existingBusiness->load('branches'),
            ], 200);
        }

        $business = DB::transaction(function () use ($validated, $user, $request, $uniqueSlug, $nichePreset, $resolvedCategories) {
            $business = Business::create([
                'name' => $validated['name'],
                'slug' => $uniqueSlug,
                'phone' => $validated['phone'] ?? $user->phone,
                'email' => $validated['email'] ?? $user->email,
                'address' => filled($validated['address'] ?? null) ? $validated['address'] : null,
                'city' => filled($validated['city'] ?? null) ? $validated['city'] : null,
                'business_categories' => $resolvedCategories,
                'branch_structure' => $validated['branch_structure'] ?? 'single_location',
                'booking_grace_period_minutes' => 60,
                'return_grace_period_minutes' => 15,
                'has_completed_onboarding' => true,
                'currency' => $validated['currency'] ?? 'IDR',
                'owner_id' => $user->id,
                'is_active' => true,
            ]);

            // Assign user as Owner
            $member = BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'is_active' => true,
                'joined_at' => Carbon::now(),
            ]);

            // Create default central branch outlet
            $branchCode = !empty($validated['initial_branch_code']) 
                ? strtoupper(trim($validated['initial_branch_code']))
                : strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $business->name), 0, 3) ?: 'PST');

            $branchName = !empty($validated['initial_branch_name'])
                ? trim($validated['initial_branch_name'])
                : ($business->name . ' Pusat');

            $branch = Affiliate::create([
                'business_id' => $business->id,
                'code' => $branchCode,
                'name' => $branchName,
                'slug' => Str::slug($business->name . '-' . $branchCode),
                'phone' => $business->phone,
                'address' => $business->address ?: null,
                'city' => $business->city ?: null,
                'booking_grace_period_minutes' => 60,
                'is_central' => true,
                'is_active' => true,
            ]);

            // Assign owner to the branch
            BranchMember::create([
                'business_member_id' => $member->id,
                'affiliate_id' => $branch->id,
            ]);

            BusinessPresetService::seedStarterCategories($business->id, $nichePreset);

            AuditLogService::log(
                $user,
                'business.created',
                'Business',
                $business->id,
                [
                    'name' => $business->name,
                    'branch' => $branch->name,
                    'niche_preset' => $nichePreset,
                ],
                null,
                $request->ip(),
                $branch->id,
                $business->id
            );

            return $business->load('branches');
        });

        return response()->json([
            'success' => true,
            'message' => 'Bisnis rental dan cabang utama berhasil didaftarkan.',
            'data' => $business,
        ], 201);
    }

    /**
     * Show business details.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $isMember = BusinessMember::where('business_id', $id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (!$isMember && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses bisnis ditolak. Anda bukan anggota aktif dari bisnis ini.',
            ], 403);
        }

        $business = Business::with(['branches', 'members.user'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $business,
        ]);
    }

    /**
     * List branches of a business.
     */
    public function branches(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $isMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (!$isMember && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan anggota aktif dari bisnis ini.',
            ], 403);
        }

        $branches = Affiliate::where('business_id', $businessId)
            ->orderBy('is_central', 'desc')
            ->orderBy('name', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $branches,
        ]);
    }

    /**
     * Update business details (Owner or Admin only).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $context = app(TenantContext::class);
        $businessId = $id ?: $context->getBusinessId();

        $member = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$member || !$member->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berhak mengubah informasi bisnis.',
            ], 403);
        }

        $business = Business::findOrFail($businessId);

        $validated = $request->validate([
            'name' => 'nullable|string|max:150',
            'slogan' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'business_categories' => 'nullable|array',
            'business_categories.*' => 'string|max:50',
            'branch_structure' => 'nullable|string|in:single_location,multi_branch,single_scalable',
            'has_completed_onboarding' => 'nullable|boolean',
            'booking_grace_period_minutes' => 'nullable|integer|min:5|max:1440',
            'auto_expire_unpaid_booking' => 'nullable|boolean',
            'auto_expire_paid_booking' => 'nullable|boolean',
            'late_pickup_end_time_mode' => 'nullable|string|in:keep_original_end,shift_if_available',
            'return_grace_period_minutes' => 'nullable|integer|min:0|max:1440',
            'late_fee_grace_minutes' => 'nullable|integer|min:0|max:1440',
            'late_fee_grace_mode' => 'nullable|string|in:forfeit,deductive',
            'late_fee_rounding_mode' => 'nullable|string|in:hourly_ceil,half_hourly_ceil,exact_minute',
            'late_fee_rounding' => 'nullable|string|in:hourly_ceil,half_hourly_ceil,exact_minute',
            'cap_late_fee_at_daily_rate' => 'nullable|boolean',
            'late_fee_cap_daily' => 'nullable|boolean',
            'default_hourly_late_fee' => 'nullable|numeric|min:0',
            'late_fee_default_rate' => 'nullable|numeric|min:0',
            'late_fee_default_type' => 'nullable|string|in:fixed,percent_daily',
            'late_fee_addon_policy' => 'nullable|string|in:follow_main_unit,per_item',
            'allow_cashier_late_fee_waiver' => 'nullable|boolean',
            'branch_unit_registration_policy' => 'nullable|string|in:self_service,require_owner_approval,owner_only',
            'enable_collateral' => 'nullable|boolean',
            'require_collateral' => 'nullable|boolean',
            'collateral_types' => 'nullable|array',
            'collateral_types.*.id' => 'nullable|string|max:64',
            'collateral_types.*.name' => 'required_with:collateral_types|string|max:100',
            'collateral_types.*.input_mode' => 'required_with:collateral_types|string|in:vault_slot,cash_deposit,note_only',
            'collateral_types.*.is_active' => 'required_with:collateral_types|boolean',
        ]);

        $oldName = $business->name;

        $updates = [];
        if (filled($validated['name'] ?? null)) {
            $updates['name'] = trim($validated['name']);
        }
        foreach (['slogan', 'phone', 'email', 'address', 'city'] as $nullableField) {
            if ($request->exists($nullableField)) {
                $updates[$nullableField] = $validated[$nullableField] ?? null;
            }
        }
        foreach ([
            'business_categories',
            'branch_structure',
            'has_completed_onboarding',
            'booking_grace_period_minutes',
            'auto_expire_unpaid_booking',
            'auto_expire_paid_booking',
            'late_pickup_end_time_mode',
            'return_grace_period_minutes',
            'late_fee_grace_mode',
            'late_fee_rounding_mode',
            'cap_late_fee_at_daily_rate',
            'late_fee_default_type',
            'late_fee_addon_policy',
            'allow_cashier_late_fee_waiver',
        ] as $optField) {
            if (array_key_exists($optField, $validated) && $validated[$optField] !== null) {
                $updates[$optField] = $validated[$optField];
            }
        }
        // Canonical alias mapping so both naming conventions persist cleanly
        if (array_key_exists('late_fee_grace_minutes', $validated) && $validated['late_fee_grace_minutes'] !== null) {
            $updates['return_grace_period_minutes'] = (int) $validated['late_fee_grace_minutes'];
        }
        if (array_key_exists('late_fee_rounding', $validated) && $validated['late_fee_rounding'] !== null) {
            $updates['late_fee_rounding_mode'] = $validated['late_fee_rounding'];
        }
        if (array_key_exists('late_fee_cap_daily', $validated) && $validated['late_fee_cap_daily'] !== null) {
            $updates['cap_late_fee_at_daily_rate'] = (bool) $validated['late_fee_cap_daily'];
        }
        if ($request->exists('default_hourly_late_fee')) {
            $updates['default_hourly_late_fee'] = $validated['default_hourly_late_fee'];
        } elseif ($request->exists('late_fee_default_rate')) {
            $updates['default_hourly_late_fee'] = $validated['late_fee_default_rate'];
        }
        if (array_key_exists('branch_unit_registration_policy', $validated) && $validated['branch_unit_registration_policy'] !== null) {
            $isOwner = ($member && $member->isOwner())
                || (string) $business->owner_id === (string) $user->id
                || $user->isPlatformAdmin()
                || $user->isSuperAdmin();
            if (!$isOwner) {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya Owner yang berhak mengubah kebijakan registrasi unit cabang.',
                ], 403);
            }
            $updates['branch_unit_registration_policy'] = $validated['branch_unit_registration_policy'];
        }
        if (array_key_exists('enable_collateral', $validated) || array_key_exists('require_collateral', $validated) || array_key_exists('collateral_types', $validated)) {
            $updates = array_merge(
                $updates,
                $this->validateAndPrepareCollateralUpdates($business, $validated)
            );
        }

        if (!empty($updates)) {
            $business->update($updates);
            if (array_key_exists('booking_grace_period_minutes', $updates)) {
                Affiliate::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->update(['booking_grace_period_minutes' => $updates['booking_grace_period_minutes']]);
            }
        }

        if (isset($updates['name']) && $updates['name'] !== $oldName) {
            Affiliate::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('is_central', true)
                ->where('name', $oldName . ' Pusat')
                ->update(['name' => $updates['name'] . ' Pusat']);
        }

        $business = $business->fresh(['branches']);

        return response()->json([
            'success' => true,
            'message' => 'Informasi bisnis berhasil diperbarui.',
            'data' => $business,
        ]);
    }

    /**
     * Validate and normalize enable_collateral, require_collateral, and collateral_types updates.
     */
    protected function validateAndPrepareCollateralUpdates(Business $business, array $validated): array
    {
        $nextEnabled = array_key_exists('enable_collateral', $validated) && $validated['enable_collateral'] !== null
            ? (bool) $validated['enable_collateral']
            : $business->isCollateralEnabled();

        $nextRequired = array_key_exists('require_collateral', $validated) && $validated['require_collateral'] !== null
            ? (bool) $validated['require_collateral']
            : $business->isCollateralRequired();

        $nextTypes = array_key_exists('collateral_types', $validated)
            ? Business::normalizeCollateralTypes($validated['collateral_types'])
            : $business->getResolvedCollateralTypes();

        if (array_key_exists('collateral_types', $validated) && empty($validated['collateral_types'])) {
            $nextTypes = [];
        }

        $activeCount = collect($nextTypes)->where('is_active', true)->count();
        if ($nextEnabled && $nextRequired && $activeCount < 1) {
            throw ValidationException::withMessages([
                'collateral_types' => ['Minimal 1 tipe jaminan harus aktif saat aturan Wajibkan Jaminan diaktifkan.'],
            ]);
        }

        $updates = [];
        if (array_key_exists('enable_collateral', $validated) && $validated['enable_collateral'] !== null) {
            $updates['enable_collateral'] = $nextEnabled;
        }
        if (array_key_exists('require_collateral', $validated) && $validated['require_collateral'] !== null) {
            $updates['require_collateral'] = $nextRequired;
        }
        if (array_key_exists('collateral_types', $validated)) {
            $updates['collateral_types'] = array_values($nextTypes);
        }

        return $updates;
    }

    /**
     * Get collateral types and rules for the active business.
     */
    public function getCollateralSettings(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int) $id : $context->getBusinessId();
        $user = $request->user();

        $isMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (!$isMember && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan anggota aktif dari bisnis ini.',
            ], 403);
        }

        $business = Business::findOrFail($businessId);

        return response()->json([
            'success' => true,
            'data' => $business->getCollateralSettings(),
        ]);
    }

    /**
     * Update collateral types and rules for the active business (Owner/Admin only).
     */
    public function updateCollateralSettings(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int) $id : $context->getBusinessId();
        $user = $request->user();

        $member = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$member || !$member->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berhak mengubah tipe & aturan jaminan.',
            ], 403);
        }

        $business = Business::findOrFail($businessId);

        $validated = $request->validate([
            'enable_collateral' => 'nullable|boolean',
            'require_collateral' => 'nullable|boolean',
            'collateral_types' => 'nullable|array',
            'collateral_types.*.id' => 'nullable|string|max:64',
            'collateral_types.*.name' => 'required_with:collateral_types|string|max:100',
            'collateral_types.*.input_mode' => 'required_with:collateral_types|string|in:vault_slot,cash_deposit,note_only',
            'collateral_types.*.is_active' => 'required_with:collateral_types|boolean',
        ]);

        $updates = $this->validateAndPrepareCollateralUpdates($business, $validated);
        if (!empty($updates)) {
            $business->update($updates);
        }

        AuditLogService::log(
            $user,
            'business.collateral_settings_updated',
            'Business',
            $business->id,
            $updates,
            null,
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => 'Tipe & aturan jaminan berhasil disimpan.',
            'data' => $business->fresh()->getCollateralSettings(),
        ]);
    }

    /**
     * Get rental rules & policies for the active business.
     */
    public function getRentalRules(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $isMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (!$isMember && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan anggota aktif dari bisnis ini.',
            ], 403);
        }

        $business = Business::findOrFail($businessId);

        return response()->json([
            'success' => true,
            'data' => $business->getRentalRules(),
        ]);
    }

    /**
     * Update rental rules & policies for the active business (Owner/Admin only).
     */
    public function updateRentalRules(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $member = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$member || !$member->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berhak mengubah kebijakan rental bisnis.',
            ], 403);
        }

        $business = Business::findOrFail($businessId);

        $validated = $request->validate([
            'id_document_limit_enabled' => 'nullable|boolean',
            'max_primary_devices_per_id' => 'nullable|integer|min:1',
            'addons_enabled' => 'nullable|boolean',
            'max_addons_per_rental' => 'nullable|integer|min:1',
            'allow_unlimited_addons' => 'nullable|boolean',
            'branch_unit_registration_policy' => 'nullable|string|in:self_service,require_owner_approval,owner_only',
        ]);

        if (array_key_exists('branch_unit_registration_policy', $validated) && $validated['branch_unit_registration_policy'] !== null) {
            $isOwner = ($member && $member->isOwner())
                || (string) $business->owner_id === (string) $user->id
                || $user->isPlatformAdmin()
                || $user->isSuperAdmin();
            if (!$isOwner) {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya Owner yang berhak mengubah kebijakan registrasi unit cabang.',
                ], 403);
            }
        }

        $updates = [];
        if (array_key_exists('id_document_limit_enabled', $validated)) {
            $updates['id_document_limit_enabled'] = (bool)$validated['id_document_limit_enabled'];
        }
        if (array_key_exists('max_primary_devices_per_id', $validated)) {
            $updates['max_primary_devices_per_id'] = (int)$validated['max_primary_devices_per_id'];
        }
        if (array_key_exists('addons_enabled', $validated)) {
            $updates['addons_enabled'] = (bool)$validated['addons_enabled'];
        }
        if (!empty($validated['allow_unlimited_addons'])) {
            $updates['max_addons_per_rental'] = null;
        } elseif (array_key_exists('max_addons_per_rental', $validated)) {
            $updates['max_addons_per_rental'] = $validated['max_addons_per_rental'] !== null
                ? (int)$validated['max_addons_per_rental']
                : null;
        }
        if (array_key_exists('branch_unit_registration_policy', $validated) && $validated['branch_unit_registration_policy'] !== null) {
            $updates['branch_unit_registration_policy'] = $validated['branch_unit_registration_policy'];
        }

        $business->update($updates);

        AuditLogService::log(
            $user,
            'business.rental_rules_updated',
            'Business',
            $business->id,
            $updates,
            null,
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => 'Kebijakan sewa dan add-on berhasil diperbarui.',
            'data' => $business->getRentalRules(),
        ]);
    }

    /**
     * List members/staff of the active business.
     */
    public function members(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $isMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (!$isMember && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan anggota aktif dari bisnis ini.',
            ], 403);
        }

        $members = BusinessMember::with(['user', 'branchMembers.branch'])
            ->where('business_id', $businessId)
            ->orderBy('id', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $members,
        ]);
    }

    /**
     * Invite/add a member to the business.
     */
    public function addMember(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang menambahkan staf.',
            ], 403);
        }

        $validated = $request->validate([
            'email' => 'required|email',
            'name' => 'nullable|string|max:150',
            'role' => 'required|in:admin,staff',
            'branch_ids' => 'nullable|array',
            'branch_ids.*' => 'integer|exists:affiliates,id',
        ]);

        // Security: Strictly verify that all assigned branches belong to THIS business
        if (!empty($validated['branch_ids'])) {
            $validBranchIds = Affiliate::where('business_id', $businessId)
                ->whereIn('id', $validated['branch_ids'])
                ->pluck('id')
                ->toArray();

            if (count($validBranchIds) !== count($validated['branch_ids'])) {
                throw ValidationException::withMessages([
                    'branch_ids' => ['Satu atau lebih cabang yang dipilih tidak valid untuk bisnis rental ini.'],
                ]);
            }
        }

        return DB::transaction(function () use ($validated, $businessId, $request) {
            // Check if user exists, or create a pending placeholder user
            $user = User::where('email', $validated['email'])->first();
            if (!$user) {
                $user = User::create([
                    'email' => $validated['email'],
                    'name' => $validated['name'] ?? explode('@', $validated['email'])[0],
                    'password' => null,
                    'role' => 'staff',
                    'is_active' => true,
                    'is_platform_admin' => false,
                ]);
            }

            // Acquire exclusive lock on target user to prevent concurrent multi-employment race conditions
            User::where('id', $user->id)->lockForUpdate()->first();

            // Constraint: a user may hold at most one active staff/employment membership in an independently owned business
            $hasOtherStaffEmployment = BusinessMember::join('businesses', 'businesses.id', '=', 'business_members.business_id')
                ->where('business_members.user_id', $user->id)
                ->where('business_members.is_active', true)
                ->where('businesses.owner_id', '!=', $user->id)
                ->where('business_members.business_id', '!=', $businessId)
                ->exists();

            if ($hasOtherStaffEmployment) {
                throw ValidationException::withMessages([
                    'email' => [
                        'Pengguna ini sudah terdaftar sebagai staf aktif di bisnis rental lain. ' .
                        'Berdasarkan kebijakan sistem, satu akun hanya dapat aktif bekerja pada satu bisnis rental pihak lain dalam satu waktu.'
                    ],
                ]);
            }

            // Check existing membership in this business
            $existing = BusinessMember::where('business_id', $businessId)
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                if ($existing->is_active) {
                    throw ValidationException::withMessages([
                        'email' => ['Pengguna ini sudah terdaftar sebagai anggota aktif bisnis ini.'],
                    ]);
                }

                // Reactivate previously resigned or deactivated membership
                $existing->update([
                    'role' => $validated['role'],
                    'is_active' => true,
                    'joined_at' => Carbon::now(),
                    'invited_by' => $request->user()->id,
                ]);
                $member = $existing;
            } else {
                $member = BusinessMember::create([
                    'business_id' => $businessId,
                    'user_id' => $user->id,
                    'role' => $validated['role'],
                    'is_active' => true,
                    'invited_by' => $request->user()->id,
                    'joined_at' => Carbon::now(),
                ]);
            }

            // Sync branch assignments
            BranchMember::where('business_member_id', $member->id)->delete();
            if (!empty($validated['branch_ids'])) {
                foreach ($validated['branch_ids'] as $branchId) {
                    BranchMember::create([
                        'business_member_id' => $member->id,
                        'affiliate_id' => $branchId,
                    ]);
                }
            }

            AuditLogService::log(
                $request->user(),
                'business_member.added',
                'BusinessMember',
                (string)$member->id,
                [
                    'target_user' => $user->name,
                    'email' => $user->email,
                    'role' => $member->role,
                    'reactivated' => (bool)$existing,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Staf berhasil didaftarkan ke bisnis rental.',
                'data' => $member->load(['user', 'branchMembers.branch']),
            ], 201);
        });
    }

    /**
     * Add a branch to the active business.
     */
    public function addBranch(Request $request, ?int $id = null): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang membuat cabang baru.',
            ], 403);
        }

        $business = Business::findOrFail($businessId);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'required|string|max:10',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'royalty_percentage' => 'nullable|numeric|min:0|max:100',
        ]);

        $code = strtoupper(trim($validated['code']));

        if (Affiliate::where('business_id', $businessId)->where('code', $code)->exists()) {
            throw ValidationException::withMessages([
                'code' => ['Kode cabang sudah digunakan di bisnis Anda.'],
            ]);
        }

        $branch = Affiliate::create([
            'business_id' => $businessId,
            'code' => $code,
            'name' => $validated['name'],
            'slug' => Str::slug($business->name . '-' . $code),
            'phone' => filled($validated['phone'] ?? null) ? $validated['phone'] : $business->phone,
            'address' => filled($validated['address'] ?? null) ? $validated['address'] : null,
            'city' => filled($validated['city'] ?? null) ? $validated['city'] : null,
            'is_central' => false,
            'royalty_percentage' => $validated['royalty_percentage'] ?? 0.00,
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Cabang baru berhasil ditambahkan.',
            'data' => $branch,
        ], 201);
    }

    /**
     * Update branch details (Owner or Admin only).
     */
    public function updateBranch(Request $request, int $id, int $branchId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ?: $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang mengubah data cabang.',
            ], 403);
        }

        $branch = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->where('business_id', $businessId)
            ->findOrFail($branchId);

        if ($context->isBranchRestricted() && !$context->canAccessBranch((int) $branch->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda hanya dapat mengubah cabang yang ditugaskan.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'required|string|max:10',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
        ]);

        $code = strtoupper(trim($validated['code']));
        $duplicateExists = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->where('business_id', $businessId)
            ->where('code', $code)
            ->where('id', '!=', $branch->id)
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'code' => ['Kode cabang sudah digunakan di bisnis Anda.'],
            ]);
        }

        $branch->update([
            'name' => trim($validated['name']),
            'code' => $code,
            'phone' => filled($validated['phone'] ?? null) ? trim($validated['phone']) : null,
            'address' => filled($validated['address'] ?? null) ? trim($validated['address']) : null,
            'city' => filled($validated['city'] ?? null) ? trim($validated['city']) : null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Informasi cabang berhasil diperbarui.',
            'data' => $branch->fresh(),
        ]);
    }

    /**
     * Reassign a staff member to another branch.
     */
    public function reassignBranch(Request $request, int $id, int $memberId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang memindahkan cabang staf.',
            ], 403);
        }

        $validated = $request->validate([
            'from_branch_id' => 'nullable|integer|exists:affiliates,id',
            'to_branch_id' => 'required|integer|exists:affiliates,id',
            'reason' => 'nullable|string|max:255',
        ]);

        $targetMember = BusinessMember::where('business_id', $businessId)
            ->where('id', $memberId)
            ->firstOrFail();

        $toBranch = Affiliate::where('business_id', $businessId)
            ->where('id', $validated['to_branch_id'])
            ->where('is_active', true)
            ->firstOrFail();

        $fromBranchId = $validated['from_branch_id'] ?? null;
        if (!$fromBranchId) {
            $firstBranch = $targetMember->branchMembers()->first();
            $fromBranchId = $firstBranch?->affiliate_id;
        }

        if ($fromBranchId && (int)$fromBranchId === (int)$toBranch->id) {
            throw ValidationException::withMessages([
                'to_branch_id' => ['Cabang tujuan tidak boleh sama dengan cabang asal.'],
            ]);
        }

        // Operational guardrail: check if user has an active unclosed shift at fromBranchId
        if ($fromBranchId) {
            $hasActiveShift = CashDrawerShift::where('branch_id', $fromBranchId)
                ->where('opened_by', $targetMember->user_id)
                ->where('status', 'open')
                ->exists();

            if ($hasActiveShift) {
                throw ValidationException::withMessages([
                    'from_branch_id' => [
                        'Staf masih memiliki shift kasir aktif yang belum ditutup pada cabang asal. ' .
                        'Tutup shift kasir terlebih dahulu sebelum memindahkan penugasan staf.'
                    ],
                ]);
            }
        }

        return DB::transaction(function () use ($targetMember, $fromBranchId, $toBranch, $user, $validated) {
            if ($fromBranchId) {
                BranchMember::where('business_member_id', $targetMember->id)
                    ->where('affiliate_id', $fromBranchId)
                    ->delete();
            } else {
                BranchMember::where('business_member_id', $targetMember->id)->delete();
            }

            BranchMember::firstOrCreate([
                'business_member_id' => $targetMember->id,
                'affiliate_id' => $toBranch->id,
            ]);

            AuditLogService::log(
                $user,
                'business_member.branch_reassigned',
                'BusinessMember',
                (string)$targetMember->id,
                [
                    'target_user' => $targetMember->user?->name ?? $targetMember->user_id,
                    'from_branch_id' => $fromBranchId,
                    'to_branch_id' => $toBranch->id,
                    'to_branch_name' => $toBranch->name,
                    'reason' => $validated['reason'] ?? 'Mutasi/penugasan cabang oleh admin',
                ],
                null,
                request()?->ip(),
                $toBranch->id
            );

            return response()->json([
                'success' => true,
                'message' => 'Penugasan cabang staf berhasil dipindahkan ke ' . $toBranch->name . '.',
                'data' => $targetMember->fresh(['user', 'branchMembers.branch']),
            ]);
        });
    }

    /**
     * Remove branch assignment from a staff member.
     */
    public function removeBranchMember(Request $request, int $id, int $memberId, int $branchId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang mencabut penugasan cabang staf.',
            ], 403);
        }

        $targetMember = BusinessMember::where('business_id', $businessId)
            ->where('id', $memberId)
            ->firstOrFail();

        $hasActiveShift = CashDrawerShift::where('branch_id', $branchId)
            ->where('opened_by', $targetMember->user_id)
            ->where('status', 'open')
            ->exists();

        if ($hasActiveShift) {
            throw ValidationException::withMessages([
                'branch_id' => [
                    'Staf masih memiliki shift kasir aktif di cabang ini. Tutup shift kasir terlebih dahulu.'
                ],
            ]);
        }

        BranchMember::where('business_member_id', $targetMember->id)
            ->where('affiliate_id', $branchId)
            ->delete();

        AuditLogService::log(
            $user,
            'business_member.branch_removed',
            'BusinessMember',
            (string)$targetMember->id,
            [
                'target_user' => $targetMember->user?->name ?? $targetMember->user_id,
                'removed_branch_id' => $branchId,
            ],
            null,
            request()?->ip(),
            $branchId
        );

        return response()->json([
            'success' => true,
            'message' => 'Penugasan cabang berhasil dicabut.',
            'data' => $targetMember->fresh(['user', 'branchMembers.branch']),
        ]);
    }

    /**
     * Update a business member's role (admin / staff).
     */
    public function updateMemberRole(Request $request, int $id, int $memberId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang mengubah peran staf.',
            ], 403);
        }

        $validated = $request->validate([
            'role' => 'required|in:admin,staff',
        ]);

        $targetMember = BusinessMember::where('business_id', $businessId)
            ->where('id', $memberId)
            ->firstOrFail();

        if ($targetMember->isOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Peran Owner bisnis tidak dapat diubah.',
            ], 422);
        }

        $targetMember->update(['role' => $validated['role']]);

        AuditLogService::log(
            $user,
            'business_member.role_updated',
            'BusinessMember',
            (string)$targetMember->id,
            [
                'target_user' => $targetMember->user?->name ?? $targetMember->user_id,
                'new_role' => $validated['role'],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Peran anggota berhasil diperbarui menjadi ' . ucfirst($validated['role']) . '.',
            'data' => $targetMember->fresh(['user', 'branchMembers.branch']),
        ]);
    }

    /**
     * Deactivate a member from the business.
     */
    public function removeMember(Request $request, int $id, int $memberId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang menonaktifkan staf dari bisnis.',
            ], 403);
        }

        $targetMember = BusinessMember::where('business_id', $businessId)
            ->where('id', $memberId)
            ->firstOrFail();

        if ($targetMember->isOwner()) {
            return response()->json([
                'success' => false,
                'message' => 'Owner bisnis tidak dapat dinonaktifkan.',
            ], 422);
        }

        // Guardrail: check active shifts across any branch of this business
        $businessBranchIds = Affiliate::where('business_id', $businessId)->pluck('id');
        $hasActiveShift = CashDrawerShift::whereIn('branch_id', $businessBranchIds)
            ->where('opened_by', $targetMember->user_id)
            ->where('status', 'open')
            ->exists();

        if ($hasActiveShift) {
            throw ValidationException::withMessages([
                'member' => [
                    'Staf masih memiliki shift kasir yang sedang aktif. Tutup shift kasir terlebih dahulu.'
                ],
            ]);
        }

        return DB::transaction(function () use ($targetMember, $user) {
            BranchMember::where('business_member_id', $targetMember->id)->delete();
            $targetMember->update(['is_active' => false]);

            AuditLogService::log(
                $user,
                'business_member.deactivated',
                'BusinessMember',
                (string)$targetMember->id,
                [
                    'target_user' => $targetMember->user?->name ?? $targetMember->user_id,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Anggota staf berhasil dinonaktifkan dari bisnis rental.',
            ]);
        });
    }

    /**
     * Set or update a manager override PIN for a member.
     */
    public function setManagerPin(Request $request, int $id, int $memberId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang mengatur PIN Manager.',
            ], 403);
        }

        if (!$request->has('pin') && $request->has('manager_pin')) {
            $request->merge(['pin' => $request->input('manager_pin')]);
        }

        $validated = $request->validate([
            'pin' => 'required|string|regex:/^\d{6}$/',
            'branch_id' => 'nullable|integer',
        ]);

        $targetMember = BusinessMember::with(['user', 'branchMembers'])
            ->where('business_id', $businessId)
            ->where('id', $memberId)
            ->firstOrFail();

        $targetBranchId = !empty($validated['branch_id'])
            ? (int) $validated['branch_id']
            : ($request->header('X-Branch-Id') && is_numeric($request->header('X-Branch-Id'))
                ? (int) $request->header('X-Branch-Id')
                : null);

        if ($targetBranchId !== null) {
            $branchExists = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                ->where('id', $targetBranchId)
                ->where('business_id', $businessId)
                ->exists();
            if (!$branchExists) {
                throw ValidationException::withMessages([
                    'branch_id' => ['Cabang tidak valid untuk bisnis rental ini.'],
                ]);
            }

            if ($context->isBranchRestricted() && !$context->canAccessBranch($targetBranchId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anda tidak berwenang mengatur PIN untuk cabang ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }

            // Validate member belongs to target branch when member already has branch assignments (non-owners)
            if (!$targetMember->isOwner()) {
                $memberBranchIds = $targetMember->branchMembers
                    ->pluck('affiliate_id')
                    ->map(fn ($b) => (int) $b)
                    ->all();
                if (empty($memberBranchIds) && $targetMember->user?->affiliate_id) {
                    $legacyBelongs = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                        ->where('id', $targetMember->user->affiliate_id)
                        ->where('business_id', $businessId)
                        ->exists();
                    if ($legacyBelongs) {
                        $memberBranchIds = [(int) $targetMember->user->affiliate_id];
                    }
                }

                if (!empty($memberBranchIds) && !in_array($targetBranchId, $memberBranchIds, true)) {
                    throw ValidationException::withMessages([
                        'member_id' => ['Anggota staf ini tidak ditugaskan pada cabang yang dipilih.'],
                    ]);
                }

                if (empty($memberBranchIds)) {
                    BranchMember::firstOrCreate([
                        'business_member_id' => $targetMember->id,
                        'affiliate_id' => $targetBranchId,
                    ]);
                }
            }
        } elseif ($context->isBranchRestricted()) {
            $memberBranchIds = $targetMember->branchMembers->pluck('affiliate_id')->map(fn ($b) => (int) $b)->all();
            if (empty(array_intersect($memberBranchIds, $context->getAllowedBranchIds()))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anggota staf berada di cabang lain.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        $pinString = (string) $validated['pin'];
        $targetUser = $targetMember->user;
        $targetUser->manager_override_pin = Hash::make($pinString);
        $targetUser->save();

        AuditLogService::log(
            $user,
            'security.manager_pin_updated',
            'User',
            (string)$targetUser->id,
            ['target_user' => $targetUser->name]
        );

        return response()->json([
            'success' => true,
            'message' => 'PIN Manager untuk ' . $targetUser->name . ' berhasil diperbarui.',
        ]);
    }

    /**
     * Revoke a manager override PIN for a member.
     */
    public function revokeManagerPin(Request $request, int $id, int $memberId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $id ? (int)$id : $context->getBusinessId();
        $user = $request->user();

        $currentMember = BusinessMember::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$currentMember || !$currentMember->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang mencabut PIN Manager.',
            ], 403);
        }

        $targetMember = BusinessMember::with(['user', 'branchMembers'])
            ->where('business_id', $businessId)
            ->where('id', $memberId)
            ->firstOrFail();

        if ($context->isBranchRestricted()) {
            $memberBranchIds = $targetMember->branchMembers->pluck('affiliate_id')->map(fn ($b) => (int) $b)->all();
            if (empty(array_intersect($memberBranchIds, $context->getAllowedBranchIds()))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anggota staf berada di cabang lain.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        $targetUser = $targetMember->user;
        $targetUser->manager_override_pin = null;
        $targetUser->save();

        AuditLogService::log(
            $user,
            'security.manager_pin_revoked',
            'User',
            (string)$targetUser->id,
            ['target_user' => $targetUser->name]
        );

        return response()->json([
            'success' => true,
            'message' => 'PIN Manager untuk ' . $targetUser->name . ' berhasil dicabut.',
        ]);
    }

    /**
     * Get booking rules (grace period, auto no-show, floating unit mode) for a branch.
     */
    public function getBranchBookingRules(Request $request, int $branchId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $context->getBusinessId();
        $user = $request->user();

        $branch = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->findOrFail($branchId);

        $isMember = BusinessMember::where('business_id', $branch->business_id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (!$isMember && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan anggota aktif dari bisnis ini.',
            ], 403);
        }

        if ($context->isBranchRestricted() && !$context->canAccessBranch((int) $branch->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda tidak ditugaskan di cabang ini.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $branch->getBookingRules(),
        ]);
    }

    /**
     * Update booking rules (grace period, auto no-show, floating unit mode) for a branch.
     */
    public function updateBranchBookingRules(Request $request, int $branchId): JsonResponse
    {
        $context = app(TenantContext::class);
        $businessId = $context->getBusinessId();
        $user = $request->user();

        $branch = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->findOrFail($branchId);

        $member = BusinessMember::where('business_id', $branch->business_id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if ((!$member || !$member->isAdmin()) && !$user->isPlatformAdmin() && !$user->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang berwenang mengubah aturan booking cabang.',
            ], 403);
        }

        if ($context->isBranchRestricted() && !$context->canAccessBranch((int) $branch->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda hanya dapat mengubah aturan booking cabang yang ditugaskan.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        $validated = $request->validate([
            'booking_grace_period_minutes' => 'nullable|integer|min:5|max:1440',
            'booking_auto_noshow' => 'nullable|boolean',
            'allow_floating_unit_booking' => 'nullable|boolean',
        ]);

        $updates = [];
        if (array_key_exists('booking_grace_period_minutes', $validated) && $validated['booking_grace_period_minutes'] !== null) {
            $updates['booking_grace_period_minutes'] = (int) $validated['booking_grace_period_minutes'];
        }
        if (array_key_exists('booking_auto_noshow', $validated) && $validated['booking_auto_noshow'] !== null) {
            $updates['booking_auto_noshow'] = (bool) $validated['booking_auto_noshow'];
        }
        if (array_key_exists('allow_floating_unit_booking', $validated) && $validated['allow_floating_unit_booking'] !== null) {
            $updates['allow_floating_unit_booking'] = (bool) $validated['allow_floating_unit_booking'];
        }

        if (!empty($updates)) {
            $branch->update($updates);
        }

        AuditLogService::log(
            $user,
            'branch.booking_rules_updated',
            'Affiliate',
            $branch->id,
            $branch->getBookingRules(),
            null,
            $request->ip(),
            $branch->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Aturan booking cabang berhasil diperbarui.',
            'data' => $branch->getBookingRules(),
        ]);
    }
}
