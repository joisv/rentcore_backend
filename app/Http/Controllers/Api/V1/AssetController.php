<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\Business;
use App\Models\PricingTier;
use App\Services\AuditLogService;
use App\Services\IdempotencyService;
use App\Services\InventoryBulkImportService;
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
    public function __construct(
        protected InventoryBulkImportService $bulkImportService
    ) {}
    /**
     * Resolve and authorize branch context strictly within the active business.
     *
     * @return array{0: int|null, 1: JsonResponse|null}
     */
    protected function resolveAuthorizedBranchId(
        Request $request,
        ?int $businessId,
        bool $requireSpecificBranch = false,
        bool $fallbackSoleBranchWhenUnrestricted = false
    ): array {
        $tenantContext = app(\App\Tenancy\TenantContext::class);

        if (!$businessId) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Konteks bisnis tidak ditemukan.',
                'code' => 'BUSINESS_REQUIRED',
            ], 403)];
        }

        $scope = $tenantContext->resolveBranchScope(
            $request,
            $businessId,
            !$tenantContext->isBranchRestricted(),
            $requireSpecificBranch,
            false,
            null,
            false,
            422,
            $fallbackSoleBranchWhenUnrestricted
        );

        return [$scope['branch_id'], $scope['error']];
    }

    /**
     * List available serialized assets at current branch.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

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

            // One batched availability pass for the branch, not one query per asset.
            $modelSlots = $availabilityService->getAvailableModelsForBranch(
                (int) $branchId,
                $startAt,
                $endAt,
                $businessId ? (int) $businessId : null,
                $request->filled('category_id') ? (int) $request->category_id : null
            )->keyBy('id');

            $perPage = max(1, min(100, (int) $request->get('per_page', 100)));
            $collection = $query->limit($perPage)->get()->unique('id')->values()->map(function (Asset $asset) use ($modelSlots, $availabilityService, $branchId) {
                $modelSlot = $modelSlots->get($asset->model_id);
                $availableIds = $modelSlot ? (array) $modelSlot->getAttribute('available_asset_ids') : [];
                $isAvailable = $modelSlot
                    && (int) $modelSlot->getAttribute('available_slots') >= 1
                    && in_array((int) $asset->id, array_map('intval', $availableIds), true);

                $asset->setAttribute('is_available_for_schedule', $isAvailable);
                $asset->setAttribute('is_available_for_window', $isAvailable);
                $asset->setAttribute('conflict_reason', $isAvailable ? null : $availabilityService->buildConflictMessage(
                    $modelSlot->name ?? ($asset->model?->name ?? 'Unit'),
                    null,
                    $branchId ? (int) $branchId : null
                ));
                $asset->setAttribute('conflict_start', null);
                $asset->setAttribute('conflict_end', null);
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

        $model = AssetModel::find($request->model_id);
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

        $business = $businessId ? Business::find($businessId) : null;
        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);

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

        // Owners may approve branch submissions from global notifications regardless of active X-Branch-Id.
        $asset = Asset::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['model.category', 'affiliate', 'submitter:id,name'])
            ->findOrFail($id);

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

        $business = $businessId ? Business::find($businessId) : null;
        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);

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

        $asset = Asset::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->with(['model.category', 'affiliate', 'submitter:id,name'])
            ->findOrFail($id);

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
            // Disallow manually setting operational statuses (rented/reserved/in_transit) unless unchanged.
            'status' => ['nullable', Rule::in(array_values(array_unique(['ready', 'maintenance', 'retired', 'lost', $asset->status])))],
            'condition_grade' => 'nullable|in:A,B,C',
            'battery_health' => 'nullable|integer|min:0|max:100',
            'hourly_late_fee' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        // Format uppercase identifiers
        if (isset($validated['asset_code'])) {
            $validated['asset_code'] = strtoupper(trim($validated['asset_code']));
        }
        if (isset($validated['serial_number'])) {
            $validated['serial_number'] = !empty($validated['serial_number']) ? strtoupper(trim($validated['serial_number'])) : null;
        }

        return DB::transaction(function () use ($request, $asset, $validated) {
            $asset = Asset::whereKey($asset->id)->lockForUpdate()->firstOrFail();

            // 4. Guard model_id change against the locked row
            if (isset($validated['model_id']) && (int)$validated['model_id'] !== (int)$asset->model_id) {
                if ($asset->bookingItems()->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Tidak dapat mengubah model katalog unit karena unit memiliki riwayat booking/transaksi rental.',
                        'code' => 'MODEL_CHANGE_RESTRICTED',
                    ], 422);
                }
                if (in_array($asset->status, ['rented', 'reserved', 'in_transit'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Tidak dapat mengubah model katalog saat unit sedang aktif disewa, dipesan, atau dalam proses mutasi.',
                        'code' => 'ACTIVE_STATE_RESTRICTED',
                    ], 422);
                }
            }

            // 5. Guard status change against the locked row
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
                if ($asset->status === 'reserved') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Status unit tidak dapat diubah secara manual saat unit sedang dipesan atau dalam antrean mutasi.',
                        'code' => 'RESERVED_STATUS_LOCKED',
                    ], 422);
                }
                if ($asset->status === 'pending_approval') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unit yang menunggu persetujuan hanya dapat diubah statusnya melalui persetujuan Owner.',
                        'code' => 'PENDING_APPROVAL_LOCKED',
                    ], 422);
                }
                if ($asset->status === 'rejected') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unit yang ditolak Owner tidak dapat diubah statusnya secara manual.',
                        'code' => 'REJECTED_STATUS_LOCKED',
                    ], 422);
                }
            }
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

        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $request->validate([
            'asset_ids' => 'required|array|min:1',
            'asset_ids.*' => [
                'integer',
                Rule::exists('assets', 'id')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'start_at' => 'required|date',
            'end_at' => 'required|date|after:start_at',
        ]);

        $startAt = \Carbon\Carbon::parse($request->start_at)->utc();
        $endAt = \Carbon\Carbon::parse($request->end_at)->utc();
        $availabilityService = app(\App\Services\BookingAvailabilityService::class);

        $results = [];
        $allAvailable = true;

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

        return IdempotencyService::execute(
            $request,
            (int) $businessId,
            'inventory.bulk_import',
            function () use ($request, $user, $businessId, $affiliateId, $isOwner, $isOwnerOrAdmin, $registrationPolicy): JsonResponse {
                $result = $this->bulkImportService->import(
                    $request->all(),
                    $user,
                    (int) $businessId,
                    (int) $affiliateId,
                    $isOwner,
                    $isOwnerOrAdmin,
                    $registrationPolicy,
                    $request->ip()
                );

                return response()->json($result['payload'], $result['status']);
            }
        );
    }
}
