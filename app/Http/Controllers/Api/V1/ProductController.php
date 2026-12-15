<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetModel;
use App\Models\Booking;
use App\Models\PricingTier;
use App\Scopes\TenantScope;
use App\Services\AuditLogService;
use App\Services\BookingAvailabilityService;
use App\Services\PricingService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function __construct(
        protected PricingService $pricingService
    ) {}

    /**
     * Enforce Owner or Admin authority to manage catalog and rates.
     */
    protected function authorizeManageProducts(Request $request): void
    {
        $user = $request->user();
        if ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin())) {
            return;
        }

        $tenant = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenant->getBusinessId() ?? (int)$request->header('X-Business-Id');
        $member = $tenant->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->isAdmin()) : false;

        if (!$isOwnerOrAdmin) {
            abort(response()->json([
                'success' => false,
                'message' => 'Hanya Owner bisnis atau Admin yang berwenang mengelola katalog produk dan tarif rental.',
                'code' => 'FORBIDDEN',
            ], 403));
        }
    }

    /**
     * Resolve branch filter for product unit counts/listings.
     *
     * @return array{0: int|null, 1: JsonResponse|null}
     */
    protected function resolveProductBranchScope(Request $request): array
    {
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        // Restricted staff stay locked to their assigned branch even if all_branches=1 is sent.
        if ($tenantContext->isBranchRestricted()) {
            return [$tenantContext->getBranchId(), null];
        }

        $scope = $tenantContext->resolveBranchScope(
            $request,
            $businessId ? (int) $businessId : null,
            true,
            false,
            false,
            null,
            false,
            422,
            false
        );

        return [$scope['branch_id'], $scope['error']];
    }

    /**
     * List all rental products (models) with filters and pricing tiers.
     */
    public function index(Request $request): JsonResponse
    {
        // Catalog entries (models) are business-level and are never hidden from a branch just
        // because another branch created them. Unit counts, however, are branch-specific and are
        // based on the authoritative current branch (assets.affiliate_id), so transferred units
        // count only at their destination. Pass all_branches=1 for a business-wide view
        // (only honored for members who are not branch-restricted).
        [$countBranchId, $branchError] = $this->resolveProductBranchScope($request);
        if ($branchError) {
            return $branchError;
        }

        $query = AssetModel::with(['category', 'pricingTiers' => function ($q) {
            $q->where('is_active', true)->orderBy('duration_hours');
        }])
        ->withCount([
            'assets' => function ($q) use ($countBranchId) {
                if ($countBranchId) {
                    $q->where('assets.affiliate_id', $countBranchId);
                }
            },
            'assets as ready_units_count' => function ($q) use ($countBranchId) {
                $q->where('status', 'ready');
                if ($countBranchId) {
                    $q->where('assets.affiliate_id', $countBranchId);
                }
            },
        ]);

        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->has('is_addon')) {
            $isAddonFilter = filter_var($request->is_addon, FILTER_VALIDATE_BOOLEAN);
            if ($isAddonFilter) {
                $query->addons();
            } else {
                $query->devices();
            }
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
        } else {
            // Archived models stay in the database for booking history but must leave the active catalog.
            $query->where('is_active', true);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('brand', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('all', false)) {
            $products = $query->orderBy('name')->get();
            return response()->json([
                'success' => true,
                'data' => $products,
            ]);
        }

        $perPage = max(1, min(50, (int) $request->get('per_page', 20)));
        $products = $query->orderBy('created_at', 'desc')->paginate($perPage);

        if ($products->currentPage() > $products->lastPage() && $products->lastPage() > 0) {
            $products = $query->orderBy('created_at', 'desc')->paginate($perPage, ['*'], 'page', $products->lastPage());
        }

        return response()->json([
            'success' => true,
            'data' => $products,
        ]);
    }

    /**
     * Get specific product details with rates and units.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        [$branchId, $branchError] = $this->resolveProductBranchScope($request);
        if ($branchError) {
            return $branchError;
        }
        $branchFilter = function ($q) use ($branchId) {
            if ($branchId) {
                $q->where('assets.affiliate_id', $branchId);
            }
        };

        $product = AssetModel::with([
            'category',
            'pricingTiers',
            'assets' => function ($q) use ($branchFilter) {
                $branchFilter($q);
                $q->with('affiliate');
            }
        ])
        ->withCount(['assets' => $branchFilter, 'assets as ready_units_count' => function ($q) use ($branchFilter) {
            $q->where('status', 'ready');
            $branchFilter($q);
        }])
        ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $product,
        ]);
    }

    /**
     * Create a new product and optional rate cards.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeManageProducts($request);

        $businessId = app(\App\Tenancy\TenantContext::class)->getBusinessId();

        $validated = $request->validate([
            'category_id' => [
                'required',
                \Illuminate\Validation\Rule::exists('asset_categories', 'id')->where(function ($q) use ($businessId) {
                    $q->where(function ($sub) use ($businessId) {
                        $sub->whereNull('business_id');
                        if ($businessId) {
                            $sub->orWhere('business_id', $businessId);
                        }
                    });
                }),
            ],
            'brand' => 'required|string|max:100',
            'name' => 'required|string|max:150',
            'slug' => [
                'nullable',
                'string',
                'max:150',
                \Illuminate\Validation\Rule::unique('asset_models', 'slug')->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'description' => 'nullable|string',
            'storage_capacity' => 'nullable|string|max:50',
            'color' => 'nullable|string|max:50',
            'standard_accessories' => 'nullable|array',
            'has_serial_number' => 'nullable|boolean',
            'requires_frp_check' => 'nullable|boolean',
            'specifications' => 'nullable|array',
            'is_addon' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'hourly_late_fee' => 'nullable|numeric|min:0',
            'late_fee_per_hour' => 'nullable|numeric|min:0',
            'image' => $request->hasFile('image') ? 'nullable|image|max:5120' : 'nullable|string',
            'image_base64' => 'nullable|string',
            'image_data' => 'nullable|string',
            'rates' => 'nullable|array',
            'rates.*.duration_unit' => 'required_with:rates|in:hour,day,week,month',
            'rates.*.duration_value' => 'required_with:rates|integer|min:1',
            'rates.*.price' => 'required_with:rates|numeric|min:0',
        ]);

        $slug = !empty($validated['slug']) 
            ? Str::slug($validated['slug']) 
            : Str::slug(trim($validated['brand'] . ' ' . $validated['name'] . (!empty($validated['storage_capacity']) ? ' ' . $validated['storage_capacity'] : '')));

        // Ensure unique slug fallback per business
        if (AssetModel::where('business_id', $businessId)->where('slug', $slug)->exists()) {
            $slug .= '-' . Str::random(5);
        }

        $imagePath = $this->handleModelImageUpload($request);

        $product = AssetModel::create([
            'business_id' => $businessId,
            'category_id' => $validated['category_id'],
            'brand' => $validated['brand'],
            'name' => $validated['name'],
            'slug' => $slug,
            'image_path' => $imagePath,
            'description' => $validated['description'] ?? null,
            'storage_capacity' => $validated['storage_capacity'] ?? null,
            'color' => $validated['color'] ?? null,
            'standard_accessories' => $validated['standard_accessories'] ?? null,
            'has_serial_number' => $validated['has_serial_number'] ?? true,
            'requires_frp_check' => $validated['requires_frp_check'] ?? false,
            'specifications' => $validated['specifications'] ?? null,
            'is_addon' => $request->has('is_addon') ? $request->boolean('is_addon') : false,
            'is_active' => $validated['is_active'] ?? true,
            'hourly_late_fee' => $validated['hourly_late_fee'] ?? $validated['late_fee_per_hour'] ?? null,
        ]);

        // Process initial rates if provided
        if (!empty($validated['rates'])) {
            foreach ($validated['rates'] as $rate) {
                $unit = strtolower($rate['duration_unit']);
                $val = (int)$rate['duration_value'];
                $hours = $this->pricingService->computeDurationHours($unit, $val);

                PricingTier::updateOrCreate(
                    [
                        'model_id' => $product->id,
                        'duration_unit' => $unit,
                        'duration_value' => $val,
                    ],
                    [
                        'business_id' => $businessId,
                        'duration_hours' => $hours,
                        'price' => $rate['price'],
                        'extension_hourly_rate' => 0.00,
                        'is_active' => true,
                    ]
                );
            }
        }

        AuditLogService::log(
            $request->user(),
            'product.created',
            'AssetModel',
            $product->id,
            $product->toArray(),
            null,
            $request->ip()
        );

        return response()->json([
            'success' => true,
            'message' => 'Produk rental baru berhasil ditambahkan.',
            'data' => $product->load(['category', 'pricingTiers']),
        ], 201);
    }

    /**
     * Update product details and optionally synchronize pricing tiers.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeManageProducts($request);

        $product = AssetModel::findOrFail($id);
        $old = $product->toArray();

        $businessId = $product->business_id ?? app(\App\Tenancy\TenantContext::class)->getBusinessId();

        $validated = $request->validate([
            'category_id' => [
                'nullable',
                \Illuminate\Validation\Rule::exists('asset_categories', 'id')->where(function ($q) use ($businessId) {
                    $q->where(function ($sub) use ($businessId) {
                        $sub->whereNull('business_id');
                        if ($businessId) {
                            $sub->orWhere('business_id', $businessId);
                        }
                    });
                }),
            ],
            'brand' => 'nullable|string|max:100',
            'name' => 'nullable|string|max:150',
            'slug' => [
                'nullable',
                'string',
                'max:150',
                \Illuminate\Validation\Rule::unique('asset_models', 'slug')->ignore($product->id)->where(function ($q) use ($businessId) {
                    if ($businessId) {
                        $q->where('business_id', $businessId);
                    }
                }),
            ],
            'description' => 'nullable|string',
            'storage_capacity' => 'nullable|string|max:50',
            'color' => 'nullable|string|max:50',
            'standard_accessories' => 'nullable|array',
            'has_serial_number' => 'nullable|boolean',
            'requires_frp_check' => 'nullable|boolean',
            'specifications' => 'nullable|array',
            'is_addon' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'hourly_late_fee' => 'nullable|numeric|min:0',
            'late_fee_per_hour' => 'nullable|numeric|min:0',
            'image' => $request->hasFile('image') ? 'nullable|image|max:5120' : 'nullable|string',
            'image_base64' => 'nullable|string',
            'image_data' => 'nullable|string',
            'remove_image' => 'nullable|boolean',
            'rates' => 'nullable|array',
            'rates.*.duration_unit' => 'required_with:rates|in:hour,day,week,month',
            'rates.*.duration_value' => 'required_with:rates|integer|min:1',
            'rates.*.price' => 'required_with:rates|numeric|min:0',
            'rates.*.is_active' => 'nullable|boolean',
        ]);

        return DB::transaction(function () use ($request, $product, $old, $validated, $businessId) {
            $productFields = collect($validated)
                ->except(['rates', 'image', 'image_base64', 'image_data', 'remove_image', 'late_fee_per_hour'])
                ->filter(fn($v) => $v !== null)
                ->toArray();
            if ($request->has('is_addon')) {
                $productFields['is_addon'] = $request->boolean('is_addon');
            }
            if ($request->exists('hourly_late_fee')) {
                $productFields['hourly_late_fee'] = $validated['hourly_late_fee'] !== null
                    ? (float) $validated['hourly_late_fee']
                    : null;
            } elseif ($request->exists('late_fee_per_hour')) {
                $productFields['hourly_late_fee'] = $validated['late_fee_per_hour'] !== null
                    ? (float) $validated['late_fee_per_hour']
                    : null;
            }

            if ($request->hasFile('image') || $this->extractBase64ImagePayload($request) !== null) {
                $productFields['image_path'] = $this->handleModelImageUpload($request, $product->image_path, $product->id);
            } elseif ($request->boolean('remove_image')) {
                $this->deleteStoredModelImage($product->image_path, $product->id);
                $productFields['image_path'] = null;
            }

            if (!empty($productFields) || array_key_exists('image_path', $productFields) || array_key_exists('hourly_late_fee', $productFields)) {
                $product->update($productFields);
            }

            if ($request->has('rates') && is_array($request->rates)) {
                $submittedKeys = [];
                foreach ($request->rates as $rate) {
                    $unit = strtolower($rate['duration_unit']);
                    $val = (int)$rate['duration_value'];
                    $hours = $this->pricingService->computeDurationHours($unit, $val);
                    $submittedKeys[] = $unit . '_' . $val;

                    PricingTier::updateOrCreate(
                        [
                            'model_id' => $product->id,
                            'duration_unit' => $unit,
                            'duration_value' => $val,
                        ],
                        [
                            'business_id' => $businessId,
                            'duration_hours' => $hours,
                            'price' => $rate['price'],
                            'extension_hourly_rate' => 0.00,
                            'is_active' => $rate['is_active'] ?? true,
                        ]
                    );
                }

                if (!empty($submittedKeys)) {
                    PricingTier::where('model_id', $product->id)
                        ->whereNotIn(DB::raw("CONCAT(duration_unit, '_', duration_value)"), $submittedKeys)
                        ->update(['is_active' => false]);
                }
            }

            AuditLogService::log(
                $request->user(),
                'product.updated',
                'AssetModel',
                $product->id,
                $product->toArray(),
                $old,
                $request->ip()
            );

            return response()->json([
                'success' => true,
                'message' => 'Data produk rental berhasil diperbarui.',
                'data' => $product->fresh(['category', 'pricingTiers']),
            ]);
        });
    }

    /**
     * Add or update rate cards for a product.
     */
    public function updateRates(Request $request, int $id): JsonResponse
    {
        $this->authorizeManageProducts($request);

        $product = AssetModel::findOrFail($id);

        $request->validate([
            'rates' => 'required|array|min:1',
            'rates.*.duration_unit' => 'required|in:hour,day,week,month',
            'rates.*.duration_value' => 'required|integer|min:1',
            'rates.*.price' => 'required|numeric|min:0',
            'rates.*.is_active' => 'nullable|boolean',
        ]);

        $createdOrUpdated = [];
        foreach ($request->rates as $rate) {
            $unit = strtolower($rate['duration_unit']);
            $val = (int)$rate['duration_value'];
            $hours = $this->pricingService->computeDurationHours($unit, $val);

            $tier = PricingTier::updateOrCreate(
                [
                    'model_id' => $product->id,
                    'duration_unit' => $unit,
                    'duration_value' => $val,
                ],
                [
                    'duration_hours' => $hours,
                    'price' => $rate['price'],
                    'extension_hourly_rate' => 0.00,
                    'is_active' => $rate['is_active'] ?? true,
                ]
            );
            $createdOrUpdated[] = $tier;
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar tarif rental produk berhasil diperbarui.',
            'data' => $product->fresh(['pricingTiers']),
        ]);
    }

    /**
     * Delete a catalog model (Owner-only, blocked while units or bookings reference it).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);

        if (!$tenantContext->isOwner() && !($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()))) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Owner yang dapat menghapus model.',
                'code' => 'OWNER_REQUIRED',
            ], 403);
        }

        try {
            $result = DB::transaction(function () use ($request, $id, $user) {
                // TenantScope keeps this lookup inside the active business; the lock serializes concurrent deletes.
                $product = AssetModel::whereKey($id)->lockForUpdate()->firstOrFail();

                // Bypass only the request business/branch scope so units in other branches never blind
                // the guard, while still excluding soft-deleted units if Asset ever adds SoftDeletes.
                $unitStatuses = Asset::withoutGlobalScope(TenantScope::class)
                    ->where('business_id', $product->business_id)
                    ->where('model_id', $id)
                    ->pluck('status');

                if ($unitStatuses->intersect(['rented', 'reserved', 'in_transit'])->isNotEmpty()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Model tidak dapat dihapus karena masih memiliki unit yang sedang disewa atau dalam mutasi.',
                        'code' => 'MODEL_HAS_ACTIVE_UNITS',
                    ], 422);
                }

                // Archived units must not block deletion; they only preserve history.
                if ($unitStatuses->reject(fn ($status) => $status === 'retired')->isNotEmpty()) {
                    $blockers = Asset::withoutGlobalScope(TenantScope::class)
                        ->where('business_id', $product->business_id)
                        ->where('model_id', $id)
                        ->where('status', '!=', 'retired')
                        ->with('affiliate:id,name')
                        ->orderBy('affiliate_id')
                        ->get(['id', 'affiliate_id', 'status', 'asset_code']);

                    $branchNames = $blockers
                        ->map(fn ($a) => $a->affiliate?->name)
                        ->filter()
                        ->unique()
                        ->values()
                        ->join(', ');
                    $codes = $blockers
                        ->pluck('asset_code')
                        ->filter()
                        ->take(5)
                        ->join(', ');
                    $suffix = $blockers->count() > 5 ? ' dll.' : '';

                    $message = "Model masih memiliki {$blockers->count()} unit terdaftar"
                        . ($branchNames !== '' ? " di cabang {$branchNames}" : '')
                        . ($codes !== '' ? " ({$codes}{$suffix})" : '')
                        . '. Hapus atau pindahkan unit tersebut terlebih dahulu.';

                    return response()->json([
                        'success' => false,
                        'message' => $message,
                        'code' => 'MODEL_HAS_UNITS',
                        'data' => [
                            'blocking_units' => $blockers->map(fn ($a) => [
                                'id' => $a->id,
                                'asset_code' => $a->asset_code,
                                'status' => $a->status,
                                'affiliate_id' => $a->affiliate_id,
                                'branch_name' => $a->affiliate?->name,
                            ])->values(),
                        ],
                    ], 422);
                }

                $bookingStatuses = Booking::withoutGlobalScope(TenantScope::class)
                    ->where('business_id', $product->business_id)
                    ->where(function ($q) use ($id) {
                        $q->where('asset_model_id', $id)
                          ->orWhereHas('items', fn ($items) => $items->where('asset_model_id', $id));
                    })
                    ->pluck('status');

                if ($bookingStatuses->intersect(BookingAvailabilityService::ACTIVE_RESERVATION_STATUSES)->isNotEmpty()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Model tidak dapat dihapus karena masih dirujuk oleh booking aktif.',
                        'code' => 'MODEL_REFERENCED_BY_BOOKINGS',
                    ], 422);
                }

                $old = $product->toArray();
                $hasRetiredUnits = $unitStatuses->contains('retired');

                // Units with history or past bookings stay referenced, so archive the model instead
                // of breaking those relations with a hard delete.
                if ($hasRetiredUnits || $bookingStatuses->isNotEmpty()) {
                    $product->update(['is_active' => false]);

                    AuditLogService::log(
                        $user,
                        'product.archived',
                        'AssetModel',
                        $id,
                        ['is_active' => false],
                        $old,
                        $request->ip()
                    );

                    return response()->json([
                        'success' => true,
                        'message' => 'Model berhasil dihapus/diarsipkan.',
                        'data' => [
                            'id' => $id,
                            'action' => 'archived',
                        ],
                    ]);
                }

                $product->delete();

                AuditLogService::log(
                    $user,
                    'product.deleted',
                    'AssetModel',
                    $id,
                    null,
                    $old,
                    $request->ip()
                );

                return $old;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                return response()->json([
                    'success' => false,
                    'message' => 'Model tidak dapat dihapus karena masih memiliki unit terdaftar.',
                    'code' => 'MODEL_HAS_UNITS',
                ], 422);
            }
            throw $e;
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $this->deleteStoredModelImage($result['image_path'] ?? null, $id);

        return response()->json([
            'success' => true,
            'message' => 'Model produk berhasil dihapus.',
        ]);
    }

    /**
     * Centralized dynamic pricing calculation endpoint.
     */
    public function calculatePrice(Request $request): JsonResponse
    {
        $request->validate([
            'model_id' => 'required|integer',
            'duration_unit' => 'required|in:hour,day,week,month',
            'duration_value' => 'required|integer|min:1',
            'start_at' => 'nullable|date',
        ]);

        $model = AssetModel::with('category')->findOrFail($request->model_id);
        $startAt = $request->filled('start_at') ? Carbon::parse($request->start_at) : Carbon::now();

        $result = $this->pricingService->calculate(
            $model,
            $request->duration_unit,
            (int)$request->duration_value,
            $startAt
        );

        return response()->json([
            'success' => true,
            'data' => [
                'price' => $result['price'],
                'extension_hourly_rate' => $result['extension_hourly_rate'],
                'duration_unit' => $result['duration_unit'],
                'duration_value' => $result['duration_value'],
                'duration_hours' => $result['duration_hours'],
                'start_at' => $result['start_at']->toIso8601String(),
                'end_at' => $result['end_at']->toIso8601String(),
                'rate_snapshot' => $result['rate_snapshot'],
            ],
        ]);
    }

    /**
     * Extract a base64 `data:image/...` payload from request fields when provided.
     */
    protected function extractBase64ImagePayload(Request $request): ?string
    {
        $candidates = [
            $request->input('image_base64'),
            $request->input('image_data'),
            !$request->hasFile('image') ? $request->input('image') : null,
            $request->input('image_path'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate)) {
                $trimmed = trim($candidate);
                if (str_starts_with($trimmed, 'data:image/')) {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    /**
     * Store uploaded model image (multipart file or base64 data URI) on public disk
     * under `models/{filename}` and delete previous image if replacing.
     */
    protected function handleModelImageUpload(Request $request, ?string $previousPath = null, ?int $modelId = null): ?string
    {
        if ($request->hasFile('image')) {
            $storedPath = $request->file('image')->store('models', 'public');
            $this->deleteStoredModelImage($previousPath, $modelId);
            return $storedPath;
        }

        $base64Payload = $this->extractBase64ImagePayload($request);
        if ($base64Payload !== null) {
            if (!preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,(.+)$/is', $base64Payload, $matches)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'image' => ['Format gambar base64 tidak valid. Gunakan JPG, PNG, WEBP, atau GIF.'],
                ]);
            }

            $ext = strtolower($matches[1]);
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }

            $decoded = base64_decode(preg_replace('/\s+/', '', $matches[2]), true);
            if ($decoded === false || $decoded === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'image' => ['Data gambar base64 tidak dapat didekode.'],
                ]);
            }

            if (strlen($decoded) > 5 * 1024 * 1024) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'image' => ['Ukuran gambar melebihi batas maksimal 5MB.'],
                ]);
            }

            $imageInfo = @getimagesizefromstring($decoded);
            $allowedMimeToExt = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
            ];
            $detectedMime = is_array($imageInfo) ? strtolower((string) ($imageInfo['mime'] ?? '')) : '';
            if (!isset($allowedMimeToExt[$detectedMime])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'image' => ['File gambar tidak valid. Pastikan file benar-benar gambar JPG, PNG, WEBP, atau GIF.'],
                ]);
            }

            $storedPath = 'models/' . Str::uuid()->toString() . '.' . $allowedMimeToExt[$detectedMime];
            Storage::disk('public')->put($storedPath, $decoded);
            $this->deleteStoredModelImage($previousPath, $modelId);

            return $storedPath;
        }

        return $previousPath;
    }

    /**
     * Remove an existing model image strictly under models/ if no other model references it.
     */
    protected function deleteStoredModelImage(?string $path, ?int $ignoreModelId = null): void
    {
        if (empty($path)) {
            return;
        }
        $clean = ltrim($path, '/');
        if (str_starts_with($clean, 'storage/')) {
            $clean = substr($clean, strlen('storage/'));
        }
        if (!preg_match('/^models\/[A-Za-z0-9._-]+$/', $clean) || str_contains($clean, '..')) {
            return;
        }
        $stillReferenced = AssetModel::withoutGlobalScopes()
            ->where('image_path', $clean)
            ->when($ignoreModelId !== null, fn ($q) => $q->where('id', '!=', $ignoreModelId))
            ->exists();
        if ($stillReferenced) {
            return;
        }
        if (Storage::disk('public')->exists($clean)) {
            Storage::disk('public')->delete($clean);
        }
    }
}
