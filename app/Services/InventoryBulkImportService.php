<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetModel;
use App\Models\PricingTier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class InventoryBulkImportService
{
    public const MAX_TOTAL_UNITS_PER_IMPORT = 500;
    public function __construct(
        protected NotificationService $notificationService
    ) {}

    /**
     * Validate and atomically import models and physical units for an authorized branch.
     *
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function import(
        array $input,
        ?User $user,
        int $businessId,
        int $affiliateId,
        bool $isOwner,
        bool $isOwnerOrAdmin,
        string $registrationPolicy,
        ?string $ipAddress = null
    ): array {
        $validator = Validator::make($input, [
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

        $items = is_array($input['items'] ?? null) ? $input['items'] : [];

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

        $existingModelsLookup = AssetModel::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->get();
        $knownModelKeys = [];
        $ownedModelImagePaths = [];
        foreach ($existingModelsLookup as $m) {
            $norm = $this->normalizeBulkLookupKey($m->name);
            if ($norm !== '') {
                $knownModelKeys[$norm] = true;
            }
            if (!empty($m->image_path)) {
                $ownedModelImagePaths[ltrim((string) $m->image_path, '/')] = true;
            }
        }

        if (!$isOwnerOrAdmin) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (!empty($item['tiers']) && is_array($item['tiers'])) {
                    return [
                        'status' => 403,
                        'payload' => [
                            'success' => false,
                            'message' => 'Hanya Owner atau Admin yang berwenang mengubah tarif paket produk.',
                            'code' => 'CATALOG_MANAGEMENT_FORBIDDEN',
                        ],
                    ];
                }
                $normName = $this->normalizeBulkLookupKey(isset($item['model_name']) ? (string) $item['model_name'] : '');
                if ($normName !== '' && !isset($knownModelKeys[$normName])) {
                    return [
                        'status' => 403,
                        'payload' => [
                            'success' => false,
                            'message' => 'Hanya Owner atau Admin yang berwenang membuat model atau kategori katalog baru.',
                            'code' => 'CATALOG_MANAGEMENT_FORBIDDEN',
                        ],
                    ];
                }
            }
        }

        $validator->after(function ($v) use ($items, $existingCodes, $existingSerials, $ownedModelImagePaths) {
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

                if (!empty($item['image_url'])) {
                    $normalizedUrl = $this->normalizeOwnedBulkImagePath((string) $item['image_url']);
                    if ($normalizedUrl === null || !isset($ownedModelImagePaths[$normalizedUrl])) {
                        $v->errors()->add("items.{$index}.image_url", 'URL gambar model tidak valid atau bukan milik bisnis ini.');
                    }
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

            $totalUnits = 0;
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $hasCode = isset($item['unit_code']) && trim((string) $item['unit_code']) !== '';
                $totalUnits += $hasCode ? 1 : max(1, (int) ($item['quantity'] ?? 1));
            }
            if ($totalUnits > self::MAX_TOTAL_UNITS_PER_IMPORT) {
                $v->errors()->add(
                    'items',
                    'Total unit dalam satu kali impor maksimal ' . self::MAX_TOTAL_UNITS_PER_IMPORT . ' unit (diterima: ' . $totalUnits . ' unit).'
                );
            }
        });

        if ($validator->fails()) {
            return [
                'status' => 422,
                'payload' => [
                    'success' => false,
                    'message' => 'Terdapat data baris impor yang tidak valid. Tidak ada unit yang disimpan.',
                    'errors' => $validator->errors()->toArray(),
                ],
            ];
        }

        $validatedItems = $validator->validated()['items'];
        $requiresApproval = !$isOwner && $registrationPolicy === 'require_owner_approval';
        $initialStatus = $requiresApproval ? 'pending_approval' : 'ready';

        return DB::transaction(function () use (
            $user,
            $businessId,
            $affiliateId,
            $validatedItems,
            $existingCodes,
            $requiresApproval,
            $initialStatus,
            $isOwnerOrAdmin,
            $ownedModelImagePaths,
            $ipAddress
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
            $firstCreatedAssetId = null;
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
                    if ($isOwnerOrAdmin) {
                        if (empty($model->image_path)) {
                            $resolvedImg = $this->resolveBulkModelImagePath($item, $ownedModelImagePaths);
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

                    $imagePath = $this->resolveBulkModelImagePath($item, $ownedModelImagePaths);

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

                    $firstCreatedAssetId ??= $asset->id;
                    $createdCodes[] = $unitCode;
                    $createdUnitsCount++;
                }
            }

            if ($requiresApproval && $user && $createdUnitsCount > 0) {
                $this->notificationService->notifyBulkUnitApprovalRequested(
                    $businessId,
                    $affiliateId,
                    $user,
                    $createdUnitsCount,
                    $createdModelsCount,
                    $createdCodes,
                    $firstCreatedAssetId
                );
            }

            AuditLogService::log(
                $user,
                $requiresApproval ? 'asset.bulk_import_approval_requested' : 'asset.bulk_imported',
                'Asset',
                $firstCreatedAssetId ?? 0,
                [
                    'created_models_count' => $createdModelsCount,
                    'created_units_count' => $createdUnitsCount,
                    'status' => $initialStatus,
                    'sample_codes' => array_slice($createdCodes, 0, 10),
                ],
                null,
                $ipAddress,
                $affiliateId
            );

            return [
                'status' => 201,
                'payload' => [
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
                ],
            ];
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

        $payload = $trimmed;
        if (str_starts_with(strtolower($trimmed), 'data:')) {
            if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/is', $trimmed, $matches)) {
                return null;
            }
            $payload = $matches[2];
        }

        $decoded = base64_decode(preg_replace('/\s+/', '', $payload), true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > 5 * 1024 * 1024) {
            return null;
        }

        $info = @getimagesizefromstring($decoded);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };
        if ($ext === null) {
            return null;
        }

        $storedPath = 'models/' . Str::uuid()->toString() . '.' . $ext;
        Storage::disk('public')->put($storedPath, $decoded);
        return $storedPath;
    }

    protected function normalizeOwnedBulkImagePath(string $rawUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if (str_starts_with($trimmed, '/storage/')) {
            $trimmed = ltrim(substr($trimmed, strlen('/storage/')), '/');
        } elseif (str_starts_with($trimmed, 'storage/')) {
            $trimmed = ltrim(substr($trimmed, strlen('storage/')), '/');
        }

        if (!preg_match('/^models\/[A-Za-z0-9._-]+$/', $trimmed) || str_contains($trimmed, '..')) {
            return null;
        }

        return $trimmed;
    }

    protected function resolveBulkModelImagePath(array $item, array $ownedModelImagePaths = []): ?string
    {
        if (!empty($item['image_base64'])) {
            $stored = $this->storeBulkModelBase64Image((string) $item['image_base64']);
            if ($stored) {
                return $stored;
            }
        }

        if (!empty($item['image_url'])) {
            $normalized = $this->normalizeOwnedBulkImagePath((string) $item['image_url']);
            if ($normalized !== null && isset($ownedModelImagePaths[$normalized])) {
                return $normalized;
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
