<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\Business;
use App\Models\PricingTier;
use App\Services\AuditLogService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AssetController extends Controller
{
    /**
     * Resolve and authorize branch context strictly within the active business.
     *
     * @return array{0: int|null, 1: JsonResponse|null}
     */
    protected function resolveAuthorizedBranchId(
        Request $request,
        ?int $businessId,
        bool $requireSpecificBranch = false,
        bool $fallbackCentralWhenUnrestricted = false
    ): array {
        $tenantContext = app(\App\Tenancy\TenantContext::class);

        if (!$businessId) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Konteks bisnis tidak ditemukan.',
                'code' => 'BUSINESS_REQUIRED',
            ], 403)];
        }

        $isAllBranches = $request->boolean('all_branches')
            || in_array((string) $request->get('branch_id'), ['all', '-1'], true)
            || in_array((string) $request->get('affiliate_id'), ['all', '-1'], true);

        $rawBranchId = $isAllBranches
            ? null
            : ($request->get('branch_id')
                ?? $request->get('affiliate_id')
                ?? $request->header('X-Branch-Id')
                ?? $tenantContext->getBranchId());

        $branchId = ($rawBranchId !== null && $rawBranchId !== '' && $rawBranchId !== 'null')
            ? (int) $rawBranchId
            : null;

        if ($requireSpecificBranch && ($isAllBranches || !$branchId)) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Cabang aktif wajib dipilih untuk mengecek ketersediaan unit booking.',
                'code' => 'BRANCH_REQUIRED',
            ], 422)];
        }

        if (!$branchId && $fallbackCentralWhenUnrestricted && !$isAllBranches) {
            $defaultBranch = \App\Models\Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->orderBy('is_central', 'desc')
                ->first();
            $branchId = $defaultBranch?->id ? (int) $defaultBranch->id : null;
        }

        if ($branchId) {
            $validBranch = \App\Models\Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
                ->where('id', $branchId)
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->exists();

            if (!$validBranch) {
                return [null, response()->json([
                    'success' => false,
                    'message' => 'Cabang tidak valid untuk bisnis rental ini.',
                    'code' => 'INVALID_BRANCH',
                ], 422)];
            }

            $user = $request->user();
            if ($user && $tenantContext->isBranchRestricted()) {
                if (!$tenantContext->canAccessBranch($branchId)) {
                    return [null, response()->json([
                        'success' => false,
                        'message' => 'Akses cabang ditolak. Anda tidak ditugaskan di cabang ini.',
                        'code' => 'BRANCH_ACCESS_DENIED',
                    ], 403)];
                }
            }
        }

        return [$branchId, null];
    }

    /**
     * List available serialized assets at current branch.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        \Illuminate\Support\Facades\Log::info('GET /assets called', [
            'user_id' => $request->user()?->id,
            'user_email' => $request->user()?->email,
            'business_id' => $businessId,
            'branch_id_param' => $request->get('branch_id'),
            'affiliate_id_param' => $request->get('affiliate_id'),
            'header_branch' => $request->header('X-Branch-Id'),
            'header_business' => $request->header('X-Business-Id'),
            'status_filter' => $request->get('status'),
            'category_id' => $request->get('category_id'),
            'search' => $request->get('search'),
        ]);

        $hasScheduleWindow = $request->filled('start_at') && $request->filled('end_at');
        [$branchId, $branchError] = $this->resolveAuthorizedBranchId(
            $request,
            $businessId ? (int) $businessId : null,
            $hasScheduleWindow,
            !$hasScheduleWindow
        );
        if ($branchError) {
            return $branchError;
        }

        $query = Asset::query()
            ->select('assets.*')
            ->where('assets.business_id', $businessId)
            ->distinct()
            ->with([
                'model.category',
                'model.pricingTiers',
                'affiliate',
                'assetModel.category',
                'branch',
                'currentActiveRental.booking',
            ]);

        if ($branchId) {
            $query->where('assets.affiliate_id', $branchId);
        }

        if ($hasScheduleWindow) {
            $query->whereIn('assets.status', \App\Services\BookingAvailabilityService::RENTABLE_ASSET_STATUSES);
        } elseif ($request->has('status')) {
            $query->where('assets.status', $request->status);
        } else {
            // Exclude rejected submissions from default active inventory views
            $query->where('assets.status', '!=', 'rejected');
        }

        if ($request->has('model_id')) {
            $query->where('assets.model_id', $request->model_id);
        }

        if ($request->has('category_id')) {
            $query->whereHas('model', function ($mq) use ($request) {
                $mq->where('category_id', $request->category_id);
            });
        }

        if ($request->has('is_addon') && $request->input('is_addon') !== null && $request->input('is_addon') !== '') {
            $isAddonFilter = filter_var($request->input('is_addon'), FILTER_VALIDATE_BOOLEAN);
            $query->whereHas('model', function ($mq) use ($isAddonFilter) {
                if ($isAddonFilter) {
                    $mq->addons();
                } else {
                    $mq->devices();
                }
            });
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('assets.asset_code', 'like', "%{$search}%")
                  ->orWhere('assets.serial_number', 'like', "%{$search}%")
                  ->orWhere('assets.imei_1', 'like', "%{$search}%")
                  ->orWhere('assets.imei_2', 'like', "%{$search}%")
                  ->orWhereHas('model', function ($mq) use ($search) {
                      $mq->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $query->orderBy('assets.created_at', 'desc')
              ->orderBy('assets.id', 'desc');

        if ($hasScheduleWindow) {
            $startAt = \Carbon\Carbon::parse($request->start_at)->utc();
            $endAt = \Carbon\Carbon::parse($request->end_at)->utc();
            $availabilityService = app(\App\Services\BookingAvailabilityService::class);
            $collection = $query->get()->unique('id')->values()->map(function (Asset $asset) use ($availabilityService, $startAt, $endAt) {
                $eval = $availabilityService->evaluateAssetWindowAvailability($asset, $startAt, $endAt);
                $asset->setAttribute('is_available_for_schedule', $eval['is_available']);
                $asset->setAttribute('is_available_for_window', $eval['is_available']);
                $asset->setAttribute('conflict_reason', $eval['conflict_reason']);
                $asset->setAttribute('conflict_start', $eval['conflict_start']);
                $asset->setAttribute('conflict_end', $eval['conflict_end']);
                return $asset;
            });
            if ($request->boolean('available_only', false)) {
                $collection = $collection->filter(fn (Asset $a) => (bool) $a->getAttribute('is_available_for_window'))->values();
            }
            return response()->json([
                'success' => true,
                'data' => $collection,
            ]);
        }

        if ($request->boolean('all', false)) {
            $assets = $query->get()->unique('id')->values();
            return response()->json([
                'success' => true,
                'data' => $assets,
            ]);
        }

        $perPage = max(1, min(50, (int) $request->get('per_page', 20)));
        $assets = $query->paginate($perPage);

        if ($assets->currentPage() > $assets->lastPage() && $assets->lastPage() > 0) {
            $assets = $query->paginate($perPage, ['*'], 'page', $assets->lastPage());
        }

        // Verify and ensure collection strictly contains unique unit IDs
        $assets->setCollection($assets->getCollection()->unique('id')->values());

        return response()->json([
            'success' => true,
            'data' => $assets,
        ]);
    }

    /**
     * Get specific asset details.
     */
    public function show(int $id): JsonResponse
    {
        $asset = Asset::with([
            'model.category',
            'model.pricingTiers',
            'affiliate',
            'assetModel.category',
            'branch',
            'currentActiveRental.booking',
        ])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $asset,
        ]);
    }

    /**
     * List catalog models with active pricing packages and optional availability counts for [start_at, end_at].
     */
    public function models(Request $request): JsonResponse
    {
        if ($request->filled('start_at') && $request->filled('end_at')) {
            return $this->modelAvailability($request);
        }

        $businessId = app(\App\Tenancy\TenantContext::class)->getBusinessId();
        $query = AssetModel::with(['category', 'pricingTiers' => function ($q) {
            $q->where('is_active', true);
        }])
        ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
        ->where('is_active', true);

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('brand', 'like', "%{$search}%");
            });
        }

        $models = $query->get();

        return response()->json([
            'success' => true,
            'data' => $models,
        ]);
    }

    /**
     * Return per-model available slot counts for a given [start_at, end_at] window at the active branch.
     */
    public function modelAvailability(Request $request): JsonResponse
    {
        $request->validate([
            'start_at' => 'required|date',
            'end_at' => 'required|date|after:start_at',
            'branch_id' => 'nullable|max:20',
            'affiliate_id' => 'nullable|max:20',
            'category_id' => 'nullable|integer|exists:asset_categories,id',
            'search' => 'nullable|string|max:100',
            'all_branches' => 'nullable',
        ]);

        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        [$branchId, $branchError] = $this->resolveAuthorizedBranchId(
            $request,
            $businessId ? (int) $businessId : null,
            true,
            false
        );
        if ($branchError) {
            return $branchError;
        }

        $startAt = \Carbon\Carbon::parse($request->start_at)->utc();
        $endAt = \Carbon\Carbon::parse($request->end_at)->utc();
        $availabilityService = app(\App\Services\BookingAvailabilityService::class);

        $models = $availabilityService->getAvailableModelsForBranch(
            (int) $branchId,
            $startAt,
            $endAt,
            (int) $businessId,
            $request->filled('category_id') ? (int) $request->category_id : null,
            $request->get('search')
        );

        return response()->json([
            'success' => true,
            'data' => $models,
            'meta' => [
                'branch_id' => (int) $branchId,
                'start_at' => $startAt->toIso8601String(),
                'end_at' => $endAt->toIso8601String(),
            ],
        ]);
    }

    /**
     * Register a new serialized device asset at outlet.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $business = $businessId ? Business::find($businessId) : null;
        $isOwner = ($member && $member->isOwner())
            || ($business && $user && (string) $business->owner_id === (string) $user->id)
            || ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()));
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->isAdmin()) : $isOwner;
        $registrationPolicy = $business ? $business->getBranchUnitRegistrationPolicy() : 'self_service';

        // Enforce owner-configured branch unit registration policy for non-owners
        if (!$isOwner && $registrationPolicy === 'owner_only') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner yang dapat mendaftarkan unit baru.',
                'code' => 'OWNER_ONLY_UNIT_REGISTRATION',
            ], 403);
        }

        $rawBranchInput = $request->get('branch_id')
            ?? $request->get('affiliate_id')
            ?? ($request->header('X-Branch-Id') ?: null)
            ?? ($tenantContext->isBranchRestricted() ? $tenantContext->getBranchId() : null);

        if ($rawBranchInput === 'all' || $rawBranchInput === '-1' || $request->boolean('all_branches')) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang aktif wajib dipilih untuk mendaftarkan unit inventaris.',
                'code' => 'BRANCH_REQUIRED',
            ], 422);
        }

        $affiliateId = ($rawBranchInput !== null && $rawBranchInput !== '' && $rawBranchInput !== 'null')
            ? (int) $rawBranchInput
            : null;

        // Branch authorization check for branch-restricted staff & admins
        if ($user && !$user->isSuperAdmin() && ($tenantContext->isBranchRestricted() || !$isOwnerOrAdmin)) {
            $allowedBranches = $tenantContext->getAllowedBranchIds();
            if (empty($allowedBranches)) {
                $allowedBranches = $member ? $member->branchMembers()->pluck('affiliate_id')->map(fn($b) => (int)$b)->toArray() : [];
            }
            if (empty($allowedBranches) && $user->affiliate_id) {
                $allowedBranches = [(int)$user->affiliate_id];
            }
            if (!empty($allowedBranches) && !in_array((int)$affiliateId, $allowedBranches, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anda tidak berwenang mendaftarkan unit di cabang ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
            if (!$isOwnerOrAdmin && empty($allowedBranches)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun Anda belum ditugaskan ke cabang manapun untuk mendaftarkan unit inventaris.',
                    'code' => 'NO_BRANCH_ASSIGNMENT',
                ], 403);
            }
        }

        if ($affiliateId && !$user->isSuperAdmin()) {
            $validBranch = \App\Models\Affiliate::where('id', $affiliateId)
                ->where('business_id', $businessId)
                ->exists();
            if (!$validBranch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cabang tidak valid untuk bisnis rental ini.',
                    'code' => 'INVALID_BRANCH',
                ], 422);
            }
        }

        $model = AssetModel::withoutGlobalScopes()->find($request->model_id);
        $serialRule = ($model && $model->has_serial_number === false)
            ? 'nullable'
            : 'required';

        $validated = $request->validate([
            'model_id' => [
                'required',
                \Illuminate\Validation\Rule::exists('asset_models', 'id')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'asset_code' => [
                'required',
                'string',
                'max:50',
                \Illuminate\Validation\Rule::unique('assets', 'asset_code')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'serial_number' => [
                $serialRule,
                'string',
                'max:100',
                \Illuminate\Validation\Rule::unique('assets', 'serial_number')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'imei_1' => 'nullable|string|max:50',
            'imei_2' => 'nullable|string|max:50',
            'condition_grade' => 'nullable|in:A,B,C',
            'battery_health' => 'nullable|integer|min:0|max:100',
            'hourly_late_fee' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        if (empty($affiliateId)) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang aktif wajib dipilih untuk mendaftarkan unit inventaris.',
                'code' => 'BRANCH_REQUIRED',
            ], 422);
        }

        $requiresApproval = !$isOwner && $registrationPolicy === 'require_owner_approval';
        $initialStatus = $requiresApproval ? 'pending_approval' : 'ready';

        $asset = Asset::create([
            'business_id' => $businessId,
            'affiliate_id' => $affiliateId,
            'model_id' => $validated['model_id'],
            'asset_code' => strtoupper(trim($validated['asset_code'])),
            'serial_number' => !empty($validated['serial_number']) ? strtoupper(trim($validated['serial_number'])) : null,
            'imei_1' => $validated['imei_1'] ?? null,
            'imei_2' => $validated['imei_2'] ?? null,
            'status' => $initialStatus,
            'condition_grade' => $validated['condition_grade'] ?? 'A',
            'battery_health' => (isset($validated['battery_health']) && $validated['battery_health'] !== '') ? (int)$validated['battery_health'] : null,
            'hourly_late_fee' => ($request->exists('hourly_late_fee') && $validated['hourly_late_fee'] !== null && $validated['hourly_late_fee'] !== '')
                ? (float) $validated['hourly_late_fee']
                : null,
            'notes' => $validated['notes'] ?? null,
            'submitted_by' => $user?->id,
            'approved_by' => $requiresApproval ? null : $user?->id,
            'approved_at' => $requiresApproval ? null : Carbon::now(),
        ]);

        if ($requiresApproval && $user) {
            app(NotificationService::class)->notifyUnitApprovalRequested($asset, $user);
        }

        AuditLogService::log(
            $user,
            $requiresApproval ? 'asset.approval_requested' : 'asset.created',
            'Asset',
            $asset->id,
            [
                'asset_code' => $asset->asset_code,
                'serial_number' => $asset->serial_number,
                'model_id' => $asset->model_id,
                'status' => $asset->status,
            ],
            null,
            $request->ip(),
            $affiliateId
        );

        return response()->json([
            'success' => true,
            'message' => $requiresApproval
                ? 'Unit baru berhasil diajukan dan menunggu persetujuan Owner.'
                : 'Perangkat elektronik berhasil didaftarkan ke inventaris.',
            'data' => $asset->load(['model.category', 'affiliate', 'submitter:id,name']),
        ], 201);
    }

    /**
     * Owner approves a branch-submitted unit (`pending_approval` -> `ready`).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $asset = Asset::with(['model.category', 'affiliate', 'submitter:id,name'])->findOrFail($id);
        $assetBusinessId = (int) ($asset->business_id ?? $businessId);
        $business = $assetBusinessId ? Business::find($assetBusinessId) : null;
        $member = $tenantContext->getMember() ?? ($assetBusinessId && $user ? $user->getBusinessMembership($assetBusinessId) : null);

        $isOwner = ($member && $member->isOwner())
            || ($business && $user && (string) $business->owner_id === (string) $user->id)
            || ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()));

        if (!$isOwner) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner yang berwenang menyetujui pengajuan unit baru.',
                'code' => 'OWNER_REQUIRED',
            ], 403);
        }

        if ($asset->status !== 'pending_approval') {
            return response()->json([
                'success' => false,
                'message' => 'Unit ini tidak sedang menunggu persetujuan.',
                'code' => 'INVALID_ASSET_STATUS',
            ], 422);
        }

        $asset->update([
            'status' => 'ready',
            'approved_by' => $user->id,
            'approved_at' => Carbon::now(),
            'rejection_reason' => null,
        ]);

        app(NotificationService::class)->notifyUnitApproved($asset, $user);

        AuditLogService::log(
            $user,
            'asset.approved',
            'Asset',
            $asset->id,
            [
                'asset_code' => $asset->asset_code,
                'submitted_by' => $asset->submitted_by,
                'status' => 'ready',
            ],
            ['status' => 'pending_approval'],
            $request->ip(),
            $asset->affiliate_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Unit baru berhasil disetujui dan kini berstatus Siap Sewa.',
            'data' => $asset->fresh(['model.category', 'affiliate', 'submitter:id,name']),
        ]);
    }

    /**
     * Owner rejects a branch-submitted unit (`pending_approval` -> `rejected`).
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $asset = Asset::with(['model.category', 'affiliate', 'submitter:id,name'])->findOrFail($id);
        $assetBusinessId = (int) ($asset->business_id ?? $businessId);
        $business = $assetBusinessId ? Business::find($assetBusinessId) : null;
        $member = $tenantContext->getMember() ?? ($assetBusinessId && $user ? $user->getBusinessMembership($assetBusinessId) : null);

        $isOwner = ($member && $member->isOwner())
            || ($business && $user && (string) $business->owner_id === (string) $user->id)
            || ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()));

        if (!$isOwner) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner yang berwenang menolak pengajuan unit baru.',
                'code' => 'OWNER_REQUIRED',
            ], 403);
        }

        if ($asset->status !== 'pending_approval') {
            return response()->json([
                'success' => false,
                'message' => 'Unit ini tidak sedang menunggu persetujuan.',
                'code' => 'INVALID_ASSET_STATUS',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        $reason = trim((string) ($validated['reason'] ?? $validated['rejection_reason'] ?? ''));
        $reasonOrNull = $reason !== '' ? $reason : null;

        $asset->update([
            'status' => 'rejected',
            'rejected_by' => $user->id,
            'rejected_at' => Carbon::now(),
            'rejection_reason' => $reasonOrNull,
        ]);

        app(NotificationService::class)->notifyUnitRejected($asset, $user, $reasonOrNull);

        AuditLogService::log(
            $user,
            'asset.rejected',
            'Asset',
            $asset->id,
            [
                'asset_code' => $asset->asset_code,
                'submitted_by' => $asset->submitted_by,
                'status' => 'rejected',
                'rejection_reason' => $reasonOrNull,
            ],
            ['status' => 'pending_approval'],
            $request->ip(),
            $asset->affiliate_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan unit baru telah ditolak.',
            'data' => $asset->fresh(['model.category', 'affiliate', 'submitter:id,name']),
        ]);
    }

    /**
     * Update asset condition, identifiers, model, notes, or maintenance status.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $asset = Asset::findOrFail($id);
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $asset->business_id ?? $tenantContext->getBusinessId();
        $user = $request->user();

        // 1. Enforce branch authorization for branch-restricted staff & admins
        if ($user && $tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int)$asset->affiliate_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda tidak berwenang mengedit unit di cabang ini.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        // 2. Prevent reassignment of business_id or affiliate_id through edit request
        if ($request->has('business_id') && (int)$request->business_id !== (int)$asset->business_id) {
            return response()->json([
                'success' => false,
                'message' => 'Bisnis pemilik unit tidak dapat diubah.',
                'code' => 'BUSINESS_REASSIGNMENT_FORBIDDEN',
            ], 422);
        }

        if ($request->has('affiliate_id') && (int)$request->affiliate_id !== (int)$asset->affiliate_id) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang penempatan unit tidak dapat diubah secara langsung melalui form edit. Gunakan fitur Mutasi Stok Antar-Cabang.',
                'code' => 'BRANCH_REASSIGNMENT_FORBIDDEN',
            ], 422);
        }

        // 3. Validation
        $validated = $request->validate([
            'model_id' => [
                'nullable',
                Rule::exists('asset_models', 'id')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'asset_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('assets', 'asset_code')->ignore($asset->id)->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'serial_number' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('assets', 'serial_number')->ignore($asset->id)->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'imei_1' => 'nullable|string|max:50',
            'imei_2' => 'nullable|string|max:50',
            'status' => 'nullable|in:ready,reserved,rented,maintenance,in_transit,retired,lost',
            'condition_grade' => 'nullable|in:A,B,C',
            'battery_health' => 'nullable|integer|min:0|max:100',
            'hourly_late_fee' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        // 4. Guard model_id change
        if (isset($validated['model_id']) && (int)$validated['model_id'] !== (int)$asset->model_id) {
            if ($asset->bookingItems()->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak dapat mengubah model katalog unit karena unit memiliki riwayat booking/transaksi rental.',
                    'code' => 'MODEL_CHANGE_RESTRICTED',
                ], 422);
            }
            if (in_array($asset->status, ['rented', 'reserved', 'in_transit'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak dapat mengubah model katalog saat unit sedang aktif disewa, dipesan, atau dalam proses mutasi.',
                    'code' => 'ACTIVE_STATE_RESTRICTED',
                ], 422);
            }
        }

        // 5. Guard status change
        if (isset($validated['status']) && $validated['status'] !== $asset->status) {
            if ($asset->status === 'rented') {
                return response()->json([
                    'success' => false,
                    'message' => 'Status unit tidak dapat diubah secara manual saat unit sedang aktif disewa pelanggan. Selesaikan pengembalian (return) terlebih dahulu.',
                    'code' => 'RENTED_STATUS_LOCKED',
                ], 422);
            }
            if ($asset->status === 'in_transit') {
                return response()->json([
                    'success' => false,
                    'message' => 'Status unit tidak dapat diubah secara manual saat unit dalam proses mutasi antar cabang. Selesaikan atau batalkan mutasi terlebih dahulu.',
                    'code' => 'IN_TRANSIT_STATUS_LOCKED',
                ], 422);
            }
            if ($asset->status === 'pending_approval') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unit yang menunggu persetujuan hanya dapat diubah statusnya melalui persetujuan Owner.',
                    'code' => 'PENDING_APPROVAL_LOCKED',
                ], 422);
            }
        }

        // Format uppercase identifiers
        if (isset($validated['asset_code'])) {
            $validated['asset_code'] = strtoupper(trim($validated['asset_code']));
        }
        if (isset($validated['serial_number'])) {
            $validated['serial_number'] = !empty($validated['serial_number']) ? strtoupper(trim($validated['serial_number'])) : null;
        }

        return DB::transaction(function () use ($request, $asset, $validated) {
            $oldValues = $asset->only([
                'model_id',
                'asset_code',
                'serial_number',
                'imei_1',
                'imei_2',
                'status',
                'condition_grade',
                'battery_health',
                'hourly_late_fee',
                'notes',
            ]);

            $updatePayload = array_filter($validated, fn($v) => $v !== null);
            if ($request->exists('hourly_late_fee')) {
                $updatePayload['hourly_late_fee'] = ($validated['hourly_late_fee'] !== null && $validated['hourly_late_fee'] !== '')
                    ? (float) $validated['hourly_late_fee']
                    : null;
            }
            $asset->update($updatePayload);

            AuditLogService::log(
                $request->user(),
                'asset.updated',
                'Asset',
                $asset->id,
                $asset->only([
                    'model_id',
                    'asset_code',
                    'serial_number',
                    'imei_1',
                    'imei_2',
                    'status',
                    'condition_grade',
                    'battery_health',
                    'hourly_late_fee',
                    'notes',
                ]),
                $oldValues,
                $request->ip(),
                $asset->affiliate_id
            );

            return response()->json([
                'success' => true,
                'message' => 'Data perangkat berhasil diperbarui.',
                'data' => $asset->fresh(['model.category', 'affiliate']),
            ]);
        });
    }

    /**
     * Check if specific assets or model units are available for requested interval.
     */
    public function checkAvailability(Request $request, ?int $id = null): JsonResponse
    {
        if ($id && !$request->has('asset_ids')) {
            $request->merge(['asset_ids' => [$id]]);
        }

        $request->validate([
            'asset_ids' => 'required|array|min:1',
            'asset_ids.*' => 'integer|exists:assets,id',
            'start_at' => 'required|date',
            'end_at' => 'required|date|after:start_at',
        ]);

        $startAt = \Carbon\Carbon::parse($request->start_at)->utc();
        $endAt = \Carbon\Carbon::parse($request->end_at)->utc();
        $availabilityService = app(\App\Services\BookingAvailabilityService::class);

        $results = [];
        $allAvailable = true;

        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        [$branchId, $branchError] = $this->resolveAuthorizedBranchId(
            $request,
            $businessId ? (int) $businessId : null,
            true,
            false
        );
        if ($branchError) {
            return $branchError;
        }

        $assets = Asset::with('model')
            ->where('business_id', $businessId)
            ->whereIn('id', $request->asset_ids)
            ->get();
        foreach ($assets as $asset) {
            $eval = $availabilityService->evaluateAssetWindowAvailability($asset, $startAt, $endAt);
            $isAvailable = $eval['is_available'];
            $conflictReason = $eval['conflict_reason'];
            if ($branchId && (int)$asset->affiliate_id !== (int)$branchId) {
                $isAvailable = false;
                $conflictReason = 'Unit tidak berada di cabang yang dipilih.';
            }
            if (!$isAvailable) {
                $allAvailable = false;
            }
            $results[] = [
                'asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'model_name' => $asset->model->name,
                'status' => $asset->status,
                'affiliate_id' => $asset->affiliate_id,
                'is_available' => $isAvailable,
                'is_available_for_window' => $isAvailable,
                'conflict_reason' => $conflictReason,
                'conflict_start' => $eval['conflict_start'],
                'conflict_end' => $eval['conflict_end'],
            ];
        }

        return response()->json([
            'success' => true,
            'all_available' => $allAvailable,
            'data' => [
                'is_available' => $allAvailable,
                'assets' => $results,
            ],
        ]);
    }

    /**
     * Delete or archive an individual inventory asset unit safely.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $asset = Asset::findOrFail($id);
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $asset->business_id ?? $tenantContext->getBusinessId();
        $user = $request->user();

        // 1. Enforce role authorization: Only Owner or Admin can delete units
        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->isAdmin()) : ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()));

        if (!$isOwnerOrAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner atau Admin yang memiliki wewenang untuk menghapus unit inventaris.',
                'code' => 'FORBIDDEN_ACTION',
            ], 403);
        }

        // 2. Branch authorization check if user is branch-constrained
        if ($user && $tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int)$asset->affiliate_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda tidak berwenang mengelola unit di cabang ini.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        // 3. Operational status checks
        if ($asset->status === 'rented' || $asset->bookingItems()->whereHas('booking', fn($q) => $q->whereIn('status', ['active', 'rented', 'confirmed', 'overdue']))->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Unit sedang dalam masa sewa aktif dan tidak dapat dihapus.',
                'code' => 'ASSET_RENTED_ACTIVE',
            ], 422);
        }

        if ($asset->status === 'in_transit') {
            return response()->json([
                'success' => false,
                'message' => 'Unit sedang dalam proses mutasi transfer antar cabang dan tidak dapat dihapus.',
                'code' => 'ASSET_IN_TRANSIT',
            ], 422);
        }

        if ($asset->status === 'reserved') {
            return response()->json([
                'success' => false,
                'message' => 'Unit telah direservasi untuk pesanan sewa mendatang dan tidak dapat dihapus.',
                'code' => 'ASSET_RESERVED',
            ], 422);
        }

        // 4. Historical integrity check (Bookings, Transfers, Exchanges)
        $hasHistoricalBookings = $asset->bookingItems()->exists();
        $hasHistoricalTransfers = \App\Models\InventoryTransfer::where('asset_id', $asset->id)->exists();
        $hasHistoricalExchanges = $asset->exchangesAsOld()->exists() || $asset->exchangesAsNew()->exists();

        $hasHistory = $hasHistoricalBookings || $hasHistoricalTransfers || $hasHistoricalExchanges;

        if ($hasHistory) {
            // Cannot hard delete without breaking database foreign key constraints & financial history.
            // Safely transition status to 'retired' (archived)
            $oldStatus = $asset->status;
            $asset->update([
                'status' => 'retired',
                'notes' => trim(($asset->notes ?? '') . " [Diarsipkan dari inventaris aktif oleh {$user->name} pada " . now()->format('Y-m-d H:i') . "]"),
            ]);

            AuditLogService::log(
                $user,
                'asset.retired',
                'Asset',
                $asset->id,
                ['status' => 'retired', 'reason' => 'historical_integrity_preservation'],
                ['status' => $oldStatus],
                $request->ip(),
                $asset->affiliate_id
            );

            return response()->json([
                'success' => true,
                'message' => 'Unit memiliki riwayat transaksi sewa/mutasi, sehingga status unit berhasil diarsipkan menjadi "Retired" untuk menjaga integritas data akuntansi.',
                'data' => [
                    'id' => $asset->id,
                    'status' => 'retired',
                    'action' => 'archived',
                ],
            ]);
        }

        // 5. If completely pristine (no transaction history), execute clean hard delete
        $oldData = $asset->toArray();
        $affiliateId = $asset->affiliate_id;
        $asset->delete();

        AuditLogService::log(
            $user,
            'asset.deleted',
            'Asset',
            $id,
            null,
            $oldData,
            $request->ip(),
            $affiliateId
        );

        return response()->json([
            'success' => true,
            'message' => 'Unit inventaris berhasil dihapus permanen.',
            'data' => [
                'id' => $id,
                'action' => 'deleted',
            ],
        ]);
    }

    /**
     * Stream a clean sample CSV template for Bulk Inventory Import.
     */
    public function downloadImportTemplate(): Response
    {
        $lines = [
            'Nama Model,Kategori,Tarif Harian,Denda Per Jam,Kode Unit,Serial Number,Add-on (Ya/Tidak),Catatan',
            'Kamera Sony A7 III,Kamera & Multimedia,250000,25000,CAM-01,SN-A73-001,Tidak,Unit mulus fullset',
            'Motor Vario 160,Kendaraan,120000,15000,MTR-01,N-4521-AB,Tidak,Termasuk 2 helm & jas hujan',
            'Tenda Camping 4P,Outdoor & Camping,75000,10000,TND-01,KODE-TND-01,Tidak,Kapasitas 4 orang waterproof',
            'Baterai Cadangan,Kamera & Multimedia,25000,5000,BAT-01,,Ya,Baterai original NP-FZ100',
        ];

        $csv = implode("\n", $lines) . "\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="template_impor_inventaris_sewakasir.csv"',
        ]);
    }

    /**
     * Atomic bulk import of models and physical units from WhatsApp text or Excel/CSV spreadsheets.
     */
    public function bulkImport(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        if (!$businessId) {
            return response()->json([
                'success' => false,
                'message' => 'Konteks bisnis tidak ditemukan.',
                'code' => 'BUSINESS_REQUIRED',
            ], 403);
        }

        $member = $tenantContext->getMember() ?? ($user ? $user->getBusinessMembership($businessId) : null);
        $business = Business::find($businessId);
        $isOwner = ($member && $member->isOwner())
            || ($business && $user && (string) $business->owner_id === (string) $user->id)
            || ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()));
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->isAdmin()) : $isOwner;
        $registrationPolicy = $business ? $business->getBranchUnitRegistrationPolicy() : 'self_service';

        if (!$isOwner && $registrationPolicy === 'owner_only') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner yang dapat mendaftarkan unit baru.',
                'code' => 'OWNER_ONLY_UNIT_REGISTRATION',
            ], 403);
        }

        $rawBranchInput = $request->get('branch_id')
            ?? $request->get('affiliate_id')
            ?? ($request->header('X-Branch-Id') ?: null)
            ?? ($tenantContext->isBranchRestricted() ? $tenantContext->getBranchId() : null);

        if ($rawBranchInput === 'all' || $rawBranchInput === '-1' || $request->boolean('all_branches')) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang aktif wajib dipilih untuk melakukan impor inventaris massal.',
                'code' => 'BRANCH_REQUIRED',
            ], 422);
        }

        $affiliateId = ($rawBranchInput !== null && $rawBranchInput !== '' && $rawBranchInput !== 'null')
            ? (int) $rawBranchInput
            : null;

        if (empty($affiliateId)) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang aktif wajib dipilih untuk melakukan impor inventaris massal.',
                'code' => 'BRANCH_REQUIRED',
            ], 422);
        }

        if ($user && !$user->isSuperAdmin() && ($tenantContext->isBranchRestricted() || !$isOwnerOrAdmin)) {
            $allowedBranches = $tenantContext->getAllowedBranchIds();
            if (empty($allowedBranches)) {
                $allowedBranches = $member ? $member->branchMembers()->pluck('affiliate_id')->map(fn ($b) => (int) $b)->toArray() : [];
            }
            if (empty($allowedBranches) && $user->affiliate_id) {
                $allowedBranches = [(int) $user->affiliate_id];
            }
            if (!empty($allowedBranches) && !in_array((int) $affiliateId, $allowedBranches, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Anda tidak berwenang mendaftarkan unit di cabang ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
            if (!$isOwnerOrAdmin && empty($allowedBranches)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun Anda belum ditugaskan ke cabang manapun untuk mendaftarkan unit inventaris.',
                    'code' => 'NO_BRANCH_ASSIGNMENT',
                ], 403);
            }
        }

        if ($affiliateId && (!$user || !$user->isSuperAdmin())) {
            $validBranch = \App\Models\Affiliate::withoutGlobalScopes()
                ->where('id', $affiliateId)
                ->where('business_id', $businessId)
                ->exists();
            if (!$validBranch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cabang tidak valid untuk bisnis rental ini.',
                    'code' => 'INVALID_BRANCH',
                ], 422);
            }
        }

        $validator = Validator::make($request->all(), [
            'items' => 'required|array|min:1|max:200',
            'items.*.model_name' => 'required|string|max:150',
            'items.*.category_name' => 'nullable|string|max:100',
            'items.*.category_hint' => 'nullable|string|max:100',
            'items.*.description' => 'nullable|string|max:2000',
            'items.*.daily_rate' => 'nullable|numeric|min:0',
            'items.*.late_fee_per_hour' => 'nullable|numeric|min:0',
            'items.*.is_addon' => 'nullable|boolean',
            'items.*.quantity' => 'nullable|integer|min:1|max:200',
            'items.*.unit_code' => 'nullable|string|max:50',
            'items.*.serial_number' => 'nullable|string|max:100',
            'items.*.condition' => 'nullable|string|in:good,excellent,fair,poor,A,B,C,a,b,c,baik,cukup,kurang',
            'items.*.initial_status' => 'nullable|string|in:ready,rented,READY,RENTED',
            'items.*.status' => 'nullable|string|in:ready,rented,READY,RENTED',
            'items.*.image_base64' => 'nullable|string',
            'items.*.image_url' => 'nullable|string|max:500',
            'items.*.tiers' => 'nullable|array|min:1',
            'items.*.tiers.*.label' => 'nullable|string|max:50',
            'items.*.tiers.*.duration_hours' => 'required_with:items.*.tiers|integer|min:1',
            'items.*.tiers.*.price' => 'required_with:items.*.tiers|numeric|min:0',
            'items.*.notes' => 'nullable|string|max:1000',
        ]);

        $items = is_array($request->input('items')) ? $request->input('items') : [];

        $existingCodes = Asset::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->pluck('asset_code')
            ->filter()
            ->mapWithKeys(fn ($code) => [strtoupper(trim((string) $code)) => true])
            ->all();

        $existingSerials = Asset::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereNotNull('serial_number')
            ->where('serial_number', '!=', '')
            ->pluck('serial_number')
            ->filter()
            ->mapWithKeys(fn ($sn) => [strtoupper(trim((string) $sn)) => true])
            ->all();

        $validator->after(function ($v) use ($items, $existingCodes, $existingSerials) {
            $seenBatchCodes = [];
            $seenBatchSerials = [];

            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }

                $rawName = isset($item['model_name']) ? trim((string) $item['model_name']) : '';
                if ($rawName === '' && !$v->errors()->has("items.{$index}.model_name")) {
                    $v->errors()->add("items.{$index}.model_name", 'Nama model wajib diisi.');
                }

                $hasDailyRate = array_key_exists('daily_rate', $item) && $item['daily_rate'] !== null && $item['daily_rate'] !== '';
                $hasTiers = !empty($item['tiers']) && is_array($item['tiers']);
                if (!$hasDailyRate && !$hasTiers && !$v->errors()->has("items.{$index}.daily_rate")) {
                    $v->errors()->add("items.{$index}.daily_rate", 'Tarif sewa atau paket durasi wajib diisi.');
                }

                $rawCode = isset($item['unit_code']) ? strtoupper(trim((string) $item['unit_code'])) : '';
                if ($rawCode !== '') {
                    if (isset($seenBatchCodes[$rawCode])) {
                        $v->errors()->add("items.{$index}.unit_code", "Kode unit '{$rawCode}' duplikat di dalam daftar impor.");
                    } elseif (isset($existingCodes[$rawCode])) {
                        $v->errors()->add("items.{$index}.unit_code", "Kode unit '{$rawCode}' sudah terdaftar di inventaris.");
                    }
                    $seenBatchCodes[$rawCode] = true;
                }

                $rawSn = isset($item['serial_number']) ? strtoupper(trim((string) $item['serial_number'])) : '';
                if ($rawSn !== '') {
                    if (isset($seenBatchSerials[$rawSn])) {
                        $v->errors()->add("items.{$index}.serial_number", "Serial number '{$rawSn}' duplikat di dalam daftar impor.");
                    } elseif (isset($existingSerials[$rawSn])) {
                        $v->errors()->add("items.{$index}.serial_number", "Serial number '{$rawSn}' sudah terdaftar di inventaris.");
                    }
                    $seenBatchSerials[$rawSn] = true;
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Terdapat data baris impor yang tidak valid. Tidak ada unit yang disimpan.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $validatedItems = $validator->validated()['items'];
        $requiresApproval = !$isOwner && $registrationPolicy === 'require_owner_approval';
        $initialStatus = $requiresApproval ? 'pending_approval' : 'ready';

        return DB::transaction(function () use (
            $request,
            $user,
            $businessId,
            $affiliateId,
            $validatedItems,
            $existingCodes,
            $requiresApproval,
            $initialStatus
        ) {
            $modelsByNormName = [];
            $existingModels = AssetModel::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->get();
            foreach ($existingModels as $existingModel) {
                $norm = $this->normalizeBulkLookupKey($existingModel->name);
                if ($norm !== '' && !isset($modelsByNormName[$norm])) {
                    $modelsByNormName[$norm] = $existingModel;
                }
            }

            $categoriesByNormName = [];
            $existingCategories = AssetCategory::withoutGlobalScopes()
                ->where(function ($q) use ($businessId) {
                    $q->where('business_id', $businessId)
                      ->orWhereNull('business_id');
                })
                ->orderByRaw('CASE WHEN business_id IS NULL THEN 1 ELSE 0 END')
                ->get();
            foreach ($existingCategories as $cat) {
                $normCat = $this->normalizeBulkLookupKey($cat->name);
                if ($normCat !== '' && !isset($categoriesByNormName[$normCat])) {
                    $categoriesByNormName[$normCat] = $cat;
                }
            }

            $usedCodes = $existingCodes;
            foreach ($validatedItems as $item) {
                $explicit = isset($item['unit_code']) ? strtoupper(trim((string) $item['unit_code'])) : '';
                if ($explicit !== '') {
                    $usedCodes[$explicit] = true;
                }
            }

            $prefixCounters = [];
            $createdModelsCount = 0;
            $createdUnitsCount = 0;
            $createdAssets = [];
            $createdCodes = [];

            foreach ($validatedItems as $item) {
                $cleanModelName = preg_replace('/\s+/', ' ', trim((string) $item['model_name']));
                $normModelName = $this->normalizeBulkLookupKey($cleanModelName);
                $isAddon = isset($item['is_addon'])
                    ? filter_var($item['is_addon'], FILTER_VALIDATE_BOOLEAN)
                    : false;
                $itemTiers = (!empty($item['tiers']) && is_array($item['tiers'])) ? $item['tiers'] : [];
                $dailyRate = isset($item['daily_rate']) && $item['daily_rate'] !== null && $item['daily_rate'] !== ''
                    ? (float) $item['daily_rate']
                    : $this->resolvePrimaryDailyRateFromTiers($itemTiers);
                $lateFee = (isset($item['late_fee_per_hour']) && $item['late_fee_per_hour'] !== '' && $item['late_fee_per_hour'] !== null)
                    ? (float) $item['late_fee_per_hour']
                    : null;

                if (isset($modelsByNormName[$normModelName])) {
                    $model = $modelsByNormName[$normModelName];
                    if (empty($model->image_path)) {
                        $resolvedImg = $this->resolveBulkModelImagePath($item);
                        if ($resolvedImg) {
                            $model->update(['image_path' => $resolvedImg]);
                        }
                    }
                    if (!empty($itemTiers)) {
                        $this->syncBulkModelPricingTiers($model->id, $itemTiers, $lateFee);
                    } else {
                        $hasTier = PricingTier::where('model_id', $model->id)->exists();
                        if (!$hasTier) {
                            PricingTier::create([
                                'model_id' => $model->id,
                                'duration_unit' => 'day',
                                'duration_value' => 1,
                                'duration_hours' => 24,
                                'price' => $dailyRate,
                                'extension_hourly_rate' => $lateFee ?? 0.00,
                                'is_active' => true,
                            ]);
                        }
                    }
                } else {
                    $rawCatName = isset($item['category_name']) && trim((string) $item['category_name']) !== ''
                        ? preg_replace('/\s+/', ' ', trim((string) $item['category_name']))
                        : (isset($item['category_hint']) ? preg_replace('/\s+/', ' ', trim((string) $item['category_hint'])) : '');
                    if ($rawCatName === '') {
                        $rawCatName = $isAddon ? 'Aksesoris' : 'Umum';
                    }
                    $normCatName = $this->normalizeBulkLookupKey($rawCatName);

                    if (isset($categoriesByNormName[$normCatName])) {
                        $category = $categoriesByNormName[$normCatName];
                    } else {
                        $baseCatSlug = Str::slug($rawCatName) ?: 'kategori';
                        $catSlug = $baseCatSlug;
                        $catCounter = 1;
                        while (AssetCategory::withoutGlobalScopes()
                            ->where('business_id', $businessId)
                            ->where('slug', $catSlug)
                            ->exists()) {
                            $catCounter++;
                            $catSlug = "{$baseCatSlug}-{$catCounter}";
                        }

                        $category = AssetCategory::create([
                            'business_id' => $businessId,
                            'name' => $rawCatName,
                            'slug' => $catSlug,
                            'is_addon' => $isAddon,
                            'is_active' => true,
                        ]);
                        $categoriesByNormName[$normCatName] = $category;
                    }

                    $brand = $this->inferBrandFromModelName($cleanModelName);
                    $baseSlug = Str::slug($cleanModelName) ?: 'model';
                    $slug = $baseSlug;
                    $slugCounter = 1;
                    while (AssetModel::withoutGlobalScopes()
                        ->where('business_id', $businessId)
                        ->where('slug', $slug)
                        ->exists()) {
                        $slugCounter++;
                        $slug = "{$baseSlug}-{$slugCounter}";
                    }

                    $imagePath = $this->resolveBulkModelImagePath($item);

                    $model = AssetModel::create([
                        'business_id' => $businessId,
                        'category_id' => $category->id,
                        'brand' => $brand,
                        'name' => $cleanModelName,
                        'slug' => $slug,
                        'image_path' => $imagePath,
                        'description' => !empty($item['description']) ? trim((string) $item['description']) : null,
                        'has_serial_number' => !empty($item['serial_number']),
                        'requires_frp_check' => false,
                        'is_addon' => $isAddon,
                        'is_active' => true,
                        'hourly_late_fee' => $lateFee,
                    ]);

                    if (!empty($itemTiers)) {
                        $this->syncBulkModelPricingTiers($model->id, $itemTiers, $lateFee);
                    } else {
                        PricingTier::create([
                            'model_id' => $model->id,
                            'duration_unit' => 'day',
                            'duration_value' => 1,
                            'duration_hours' => 24,
                            'price' => $dailyRate,
                            'extension_hourly_rate' => $lateFee ?? 0.00,
                            'is_active' => true,
                        ]);
                    }

                    $modelsByNormName[$normModelName] = $model;
                    $createdModelsCount++;
                }

                $explicitUnitCode = isset($item['unit_code']) ? strtoupper(trim((string) $item['unit_code'])) : '';
                $unitQuantity = $explicitUnitCode !== '' ? 1 : max(1, (int) ($item['quantity'] ?? 1));

                $conditionGrade = $this->mapConditionToGrade($item['condition'] ?? 'good');
                $serialNumber = !empty($item['serial_number'])
                    ? strtoupper(trim((string) $item['serial_number']))
                    : null;

                $requestedStatus = strtolower(trim((string) ($item['initial_status'] ?? $item['status'] ?? 'ready')));
                if (!in_array($requestedStatus, ['ready', 'rented'], true)) {
                    $requestedStatus = 'ready';
                }
                $resolvedUnitStatus = $requiresApproval ? 'pending_approval' : $requestedStatus;

                for ($qIdx = 0; $qIdx < $unitQuantity; $qIdx++) {
                    if ($explicitUnitCode !== '' && $qIdx === 0) {
                        $unitCode = $explicitUnitCode;
                    } else {
                        $prefix = $this->deriveUnitCodePrefix($cleanModelName);
                        $seq = ($prefixCounters[$prefix] ?? 0) + 1;
                        do {
                            $candidate = sprintf('%s-%02d', $prefix, $seq);
                            $seq++;
                        } while (isset($usedCodes[$candidate]));
                        $prefixCounters[$prefix] = $seq - 1;
                        $unitCode = $candidate;
                    }
                    $usedCodes[$unitCode] = true;

                    $asset = Asset::create([
                        'business_id' => $businessId,
                        'affiliate_id' => $affiliateId,
                        'model_id' => $model->id,
                        'asset_code' => $unitCode,
                        'serial_number' => $unitQuantity === 1 ? $serialNumber : null,
                        'status' => $resolvedUnitStatus,
                        'condition_grade' => $conditionGrade,
                        'hourly_late_fee' => $lateFee,
                        'notes' => !empty($item['notes']) ? trim((string) $item['notes']) : null,
                        'submitted_by' => $user?->id,
                        'approved_by' => $requiresApproval ? null : $user?->id,
                        'approved_at' => $requiresApproval ? null : Carbon::now(),
                    ]);

                    $createdAssets[] = $asset;
                    $createdCodes[] = $unitCode;
                    $createdUnitsCount++;
                }
            }

            if ($requiresApproval && $user && $createdUnitsCount > 0) {
                app(NotificationService::class)->notifyBulkUnitApprovalRequested(
                    (int) $businessId,
                    $affiliateId ? (int) $affiliateId : null,
                    $user,
                    $createdUnitsCount,
                    $createdModelsCount,
                    $createdCodes,
                    $createdAssets[0]->id ?? null
                );
            }

            AuditLogService::log(
                $user,
                $requiresApproval ? 'asset.bulk_import_approval_requested' : 'asset.bulk_imported',
                'Asset',
                $createdAssets[0]->id ?? 0,
                [
                    'created_models_count' => $createdModelsCount,
                    'created_units_count' => $createdUnitsCount,
                    'status' => $initialStatus,
                    'sample_codes' => array_slice($createdCodes, 0, 10),
                ],
                null,
                $request->ip(),
                $affiliateId ? (int) $affiliateId : null
            );

            return response()->json([
                'success' => true,
                'message' => $requiresApproval
                    ? "{$createdUnitsCount} unit berhasil diajukan dan menunggu persetujuan Owner."
                    : "{$createdUnitsCount} unit inventaris berhasil diimpor.",
                'created_models_count' => $createdModelsCount,
                'created_units_count' => $createdUnitsCount,
                'status' => $initialStatus,
                'errors' => [],
                'data' => [
                    'created_models_count' => $createdModelsCount,
                    'created_units_count' => $createdUnitsCount,
                    'status' => $initialStatus,
                    'errors' => [],
                ],
            ], 201);
        });
    }

    protected function normalizeBulkLookupKey(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        return mb_strtolower(preg_replace('/\s+/', ' ', trim($value)));
    }

    protected function inferBrandFromModelName(string $modelName): string
    {
        $lower = mb_strtolower($modelName);
        $knownBrands = [
            'iphone' => 'Apple',
            'ipad' => 'Apple',
            'macbook' => 'Apple',
            'apple' => 'Apple',
            'playstation' => 'Sony',
            'ps4' => 'Sony',
            'ps5' => 'Sony',
            'sony' => 'Sony',
            'anker' => 'Anker',
            'samsung' => 'Samsung',
            'galaxy' => 'Samsung',
            'canon' => 'Canon',
            'nikon' => 'Nikon',
            'fujifilm' => 'Fujifilm',
            'dji' => 'DJI',
            'gopro' => 'GoPro',
            'nintendo' => 'Nintendo',
            'xiaomi' => 'Xiaomi',
            'vario' => 'Honda',
            'honda' => 'Honda',
            'yamaha' => 'Yamaha',
            'eiger' => 'Eiger',
            'consina' => 'Consina',
        ];

        foreach ($knownBrands as $keyword => $brand) {
            if (str_contains($lower, $keyword)) {
                return $brand;
            }
        }

        $parts = preg_split('/\s+/', trim($modelName));
        $firstWord = $parts[0] ?? 'Umum';
        return mb_substr($firstWord !== '' ? $firstWord : 'Umum', 0, 100);
    }

    protected function deriveUnitCodePrefix(string $modelName): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9\s]/', '', $modelName));
        $words = array_values(array_filter(preg_split('/\s+/', trim($clean))));
        if (empty($words)) {
            return 'UNIT';
        }

        if (count($words) === 1) {
            return substr($words[0], 0, 6) ?: 'UNIT';
        }

        $prefix = substr($words[0], 0, 3) . substr($words[1], 0, 3);
        return substr($prefix, 0, 6) ?: 'UNIT';
    }

    protected function mapConditionToGrade(?string $condition): string
    {
        $norm = strtolower(trim((string) ($condition ?? 'good')));
        return match ($norm) {
            'b', 'fair', 'cukup', 'normal' => 'B',
            'c', 'poor', 'kurang' => 'C',
            default => 'A',
        };
    }

    protected function storeBulkModelBase64Image(?string $rawBase64): ?string
    {
        if ($rawBase64 === null) {
            return null;
        }
        $trimmed = trim($rawBase64);
        if ($trimmed === '') {
            return null;
        }

        $ext = 'jpg';
        $payload = $trimmed;
        if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,(.+)$/is', $trimmed, $matches)) {
            $ext = strtolower($matches[1]);
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }
            $payload = $matches[2];
        }

        $decoded = base64_decode(preg_replace('/\s+/', '', $payload), true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > 5 * 1024 * 1024) {
            return null;
        }

        $storedPath = 'models/' . Str::uuid()->toString() . '.' . $ext;
        Storage::disk('public')->put($storedPath, $decoded);
        return $storedPath;
    }

    protected function resolveBulkModelImagePath(array $item): ?string
    {
        if (!empty($item['image_base64'])) {
            $stored = $this->storeBulkModelBase64Image((string) $item['image_base64']);
            if ($stored) {
                return $stored;
            }
        }

        if (!empty($item['image_url'])) {
            $rawUrl = trim((string) $item['image_url']);
            if (str_starts_with($rawUrl, '/storage/')) {
                return ltrim(substr($rawUrl, strlen('/storage/')), '/');
            }
            if (str_starts_with($rawUrl, 'storage/')) {
                return ltrim(substr($rawUrl, strlen('storage/')), '/');
            }
            if (str_starts_with($rawUrl, 'models/')) {
                return $rawUrl;
            }
        }

        return null;
    }

    protected function resolvePrimaryDailyRateFromTiers(array $tiers): float
    {
        if (empty($tiers)) {
            return 0.0;
        }
        foreach ($tiers as $t) {
            if (is_array($t) && (int) ($t['duration_hours'] ?? 0) === 24) {
                return (float) ($t['price'] ?? 0);
            }
        }
        $longestTier = null;
        foreach ($tiers as $t) {
            if (!is_array($t)) {
                continue;
            }
            if ($longestTier === null || (int) ($t['duration_hours'] ?? 0) >= (int) ($longestTier['duration_hours'] ?? 0)) {
                $longestTier = $t;
            }
        }
        return $longestTier !== null ? (float) ($longestTier['price'] ?? 0) : 0.0;
    }

    protected function syncBulkModelPricingTiers(int $modelId, array $tiers, ?float $lateFee = null): void
    {
        foreach ($tiers as $tier) {
            if (!is_array($tier)) {
                continue;
            }
            $hours = max(1, (int) ($tier['duration_hours'] ?? 24));
            $price = max(0, (float) ($tier['price'] ?? 0));

            if ($hours % 24 === 0) {
                $unit = 'day';
                $val = intdiv($hours, 24);
            } else {
                $unit = 'hour';
                $val = $hours;
            }

            PricingTier::updateOrCreate(
                [
                    'model_id' => $modelId,
                    'duration_unit' => $unit,
                    'duration_value' => $val,
                ],
                [
                    'duration_hours' => $hours,
                    'price' => $price,
                    'extension_hourly_rate' => $lateFee ?? 0.00,
                    'is_active' => true,
                ]
            );
        }
    }
}
