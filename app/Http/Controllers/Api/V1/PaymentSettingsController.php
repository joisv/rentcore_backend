<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentSettingRequest;
use App\Models\Affiliate;
use App\Models\Business;
use App\Models\PaymentMethod;
use App\Services\AuditLogService;
use App\Services\QrisService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PaymentSettingsController extends Controller
{
    /**
     * Check if user is an authorized Owner or Admin.
     */
    protected function checkIsOwnerOrAdmin(Request $request, Business $business): bool
    {
        $user = $request->user();
        if (!$user) {
            return false;
        }

        if ($user->isSuperAdmin() || $user->isPlatformAdmin()) {
            return true;
        }

        $membership = $user->getBusinessMembership($business->id);
        if ($membership && in_array(strtolower($membership->role), ['owner', 'admin'])) {
            return true;
        }

        return false;
    }

    /**
     * Purge all payment setting & method caches for a business and optional branch.
     */
    public static function purgeCache(?int $businessId, ?int $branchId = null): void
    {
        if ($branchId) {
            Cache::forget("branch_{$branchId}_payment_settings");
            Cache::forget("branch_{$branchId}_payment_methods");
        }
        if ($businessId) {
            Cache::forget("business_{$businessId}_payment_settings");
            Cache::forget("business_{$businessId}_payment_methods");

            $business = Business::find($businessId);
            if ($business) {
                foreach ($business->branches()->pluck('id') as $bId) {
                    Cache::forget("branch_{$bId}_payment_settings");
                    Cache::forget("branch_{$bId}_payment_methods");
                }
            }
        }
        Cache::forget("branch_null_payment_settings");
        Cache::forget("branch_null_payment_methods");
    }

    /**
     * Format shared payment configuration payload cleanly without user-specific permission flags.
     */
    protected function formatSettingsData(Business $business, ?int $branchId): array
    {
        $config = $business->getPaymentMethodsConfig($branchId);
        $qrisImageUrl = $business->getQrisImageUrl($branchId);
        $hasQrisImage = !empty($config['qris_image_path']);

        $isBranchOverride = false;
        if ($branchId) {
            $branch = $business->branches()->find($branchId);
            $isBranchOverride = $branch && !empty($branch->payment_methods_config_override);
        }

        return [
            'business_id' => $business->id,
            'branch_id' => $branchId ? (int)$branchId : null,
            'is_branch_override' => $isBranchOverride,
            'config' => [
                'ewallet_enabled' => (bool)($config['ewallet_enabled'] ?? true),
                'ewallet_providers' => [
                    'shopeepay' => (bool)($config['ewallet_providers']['shopeepay'] ?? true),
                    'dana' => (bool)($config['ewallet_providers']['dana'] ?? true),
                    'gopay' => (bool)($config['ewallet_providers']['gopay'] ?? true),
                    'linkaja' => (bool)($config['ewallet_providers']['linkaja'] ?? true),
                    'ovo' => (bool)($config['ewallet_providers']['ovo'] ?? true),
                ],
                'has_qris_image' => $hasQrisImage,
                'qris_statis_enabled' => $hasQrisImage && (bool)($config['qris_statis_enabled'] ?? false),
                'is_dynamic_qris_enabled' => $hasQrisImage
                    && !empty($config['qris_raw_payload'])
                    && (bool)($config['is_dynamic_qris_enabled'] ?? false),
                'qris_raw_payload' => $config['qris_raw_payload'] ?? null,
                'qris_image_path' => $config['qris_image_path'] ?? null,
                'qris_image_url' => $qrisImageUrl,
                'cash_enabled' => (bool)($config['cash_enabled'] ?? true),
                'bank_transfer_enabled' => (bool)($config['bank_transfer_enabled'] ?? true),
            ],
        ];
    }

    /**
     * Get effective payment method configuration for business/branch.
     */
    public function getSettings(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $branchId = null;
        if ($request->has('branch_id')) {
            $rawBranch = $request->get('branch_id');
            if ($rawBranch !== null && $rawBranch !== '' && $rawBranch !== 'null' && $rawBranch !== 'all') {
                $branchId = (int)$rawBranch;
            }
        } elseif ($request->header('X-Branch-Id')) {
            $headerBranch = trim((string)$request->header('X-Branch-Id'));
            if ($headerBranch !== '' && $headerBranch !== 'null' && $headerBranch !== 'all' && is_numeric($headerBranch)) {
                $branchId = (int)$headerBranch;
            }
        } elseif ($tenantContext->isBranchRestricted()) {
            $branchId = $tenantContext->getBranchId();
        } elseif (!$businessId && $user?->affiliate_id) {
            $branchId = (int)$user->affiliate_id;
        }

        if ($tenantContext->isBranchRestricted()) {
            $branchId = $branchId ?? $tenantContext->getBranchId();
            if (!$branchId || !$tenantContext->canAccessBranch($branchId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        $business = Business::find($businessId);
        if (!$business && $branchId) {
            $branch = Affiliate::find($branchId);
            $business = $branch?->business;
        }

        if (!$business) {
            return response()->json([
                'success' => false,
                'message' => 'Bisnis tidak ditemukan.',
            ], 404);
        }

        if ($branchId !== null) {
            $belongsToBusiness = Affiliate::withoutGlobalScopes()
                ->where('id', $branchId)
                ->where('business_id', $business->id)
                ->exists();
            if (!$belongsToBusiness) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Cabang tidak ditemukan pada bisnis ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        $cacheKey = $branchId ? "branch_{$branchId}_payment_settings" : "business_{$businessId}_payment_settings";
        $data = Cache::remember($cacheKey, 3600, function () use ($business, $branchId) {
            return $this->formatSettingsData($business, $branchId);
        });
        $data['is_owner_or_admin'] = $this->checkIsOwnerOrAdmin($request, $business);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Update payment method configuration (Owner & Admin only).
     */
    public function updateSettings(PaymentSettingRequest $request): JsonResponse
    {
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $business = Business::findOrFail($businessId);

        if (!$this->checkIsOwnerOrAdmin($request, $business)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Hanya Owner dan Admin yang memiliki otorisasi untuk mengubah konfigurasi metode pembayaran.',
            ], 403);
        }

        $validated = $request->validated();
        $qrisService = app(QrisService::class);

        $branchId = null;
        if (array_key_exists('branch_id', $validated)) {
            $rawBranch = $validated['branch_id'];
            if ($rawBranch !== null && $rawBranch !== '' && $rawBranch !== 'null' && $rawBranch !== 'all') {
                $branchId = (int)$rawBranch;
            }
        } elseif ($request->has('branch_id')) {
            $rawBranch = $request->input('branch_id');
            if ($rawBranch !== null && $rawBranch !== '' && $rawBranch !== 'null' && $rawBranch !== 'all') {
                $branchId = (int)$rawBranch;
            }
        } elseif ($request->header('X-Branch-Id')) {
            $headerBranch = trim((string)$request->header('X-Branch-Id'));
            if ($headerBranch !== '' && $headerBranch !== 'null' && $headerBranch !== 'all' && is_numeric($headerBranch)) {
                $branchId = (int)$headerBranch;
            }
        }

        if ($tenantContext->isBranchRestricted()) {
            if (!$branchId || !$tenantContext->canAccessBranch($branchId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak. Admin cabang hanya dapat mengubah konfigurasi pembayaran cabang yang ditugaskan.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        $branch = null;
        if ($branchId) {
            $branch = $business->branches()->withoutGlobalScope(\App\Scopes\TenantScope::class)->find($branchId);
            if (!$branch) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses cabang ditolak. Cabang tidak ditemukan pada bisnis ini.',
                    'code' => 'BRANCH_ACCESS_DENIED',
                ], 403);
            }
        }

        // Get existing config to merge
        $currentConfig = $branch && !empty($branch->payment_methods_config_override)
            ? $branch->payment_methods_config_override
            : ($business->payment_methods_config ?? [
                'ewallet_enabled' => true,
                'ewallet_providers' => [
                    'shopeepay' => true,
                    'dana' => true,
                    'gopay' => true,
                    'linkaja' => true,
                    'ovo' => true,
                ],
                'qris_statis_enabled' => true,
                'is_dynamic_qris_enabled' => false,
                'qris_raw_payload' => null,
                'qris_image_path' => null,
                'cash_enabled' => true,
                'bank_transfer_enabled' => true,
            ]);

        $newConfig = $currentConfig;

        // Normalization helper for booleans across JSON and multipart/form-data
        $toBool = function ($val, $default = false): bool {
            if ($val === null) return $default;
            return filter_var($val, FILTER_VALIDATE_BOOLEAN);
        };

        if ($request->hasAny(['ewallet_enabled', 'wallet_enable', 'wallet_enabled', 'e_wallet_enabled', 'is_wallet_enabled'])) {
            $rawVal = $request->input('ewallet_enabled')
                ?? $request->input('wallet_enable')
                ?? $request->input('wallet_enabled')
                ?? $request->input('e_wallet_enabled')
                ?? $request->input('is_wallet_enabled');
            $newConfig['ewallet_enabled'] = $toBool($rawVal, true);
        }

        $defaultProviders = [
            'shopeepay' => true,
            'dana' => true,
            'gopay' => true,
            'linkaja' => true,
            'ovo' => true,
        ];
        $existingProviders = is_array($newConfig['ewallet_providers'] ?? null)
            ? $newConfig['ewallet_providers']
            : [];
        $normalizedProviders = array_merge($defaultProviders, $existingProviders);
        foreach ($normalizedProviders as $provKey => $provVal) {
            $normalizedProviders[$provKey] = $toBool($provVal, true);
        }

        if ($request->has('ewallet_providers') && is_array($request->input('ewallet_providers'))) {
            $providers = $request->input('ewallet_providers');
            foreach ($providers as $provKey => $provVal) {
                $normalizedProviders[$provKey] = $toBool($provVal, true);
            }
        }
        if ($request->has('gopay_enabled')) {
            $normalizedProviders['gopay'] = $toBool($request->input('gopay_enabled'), true);
        }
        $newConfig['ewallet_providers'] = $normalizedProviders;

        if ($request->hasAny(['qris_statis_enabled', 'static_qris', 'is_qris_enabled', 'qris_enabled'])) {
            $rawVal = $request->input('qris_statis_enabled')
                ?? $request->input('static_qris')
                ?? $request->input('is_qris_enabled')
                ?? $request->input('qris_enabled');
            $newConfig['qris_statis_enabled'] = $toBool($rawVal, false);
        }

        if ($request->hasAny(['cash_enabled', 'is_cash_enabled'])) {
            $rawVal = $request->input('cash_enabled') ?? $request->input('is_cash_enabled');
            $newConfig['cash_enabled'] = $toBool($rawVal, true);
        }

        if ($request->hasAny(['bank_transfer_enabled', 'is_bank_transfer_enabled', 'transfer_enabled'])) {
            $rawVal = $request->input('bank_transfer_enabled')
                ?? $request->input('is_bank_transfer_enabled')
                ?? $request->input('transfer_enabled');
            $newConfig['bank_transfer_enabled'] = $toBool($rawVal, true);
        }

        // Handle QR image removal (never delete the parent business's shared QRIS when editing a branch)
        $businessSharedQrisPath = $business->payment_methods_config['qris_image_path'] ?? null;
        $deleteOldQrisIfOwned = function (?string $oldPath, ?string $newPath = null) use ($branch, $businessSharedQrisPath): void {
            if (empty($oldPath) || $oldPath === $newPath) {
                return;
            }
            if ($branch && $oldPath === $businessSharedQrisPath) {
                return;
            }
            if (Storage::disk('local')->exists($oldPath)) {
                Storage::disk('local')->delete($oldPath);
            }
            if (Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        };

        if (!empty($validated['remove_qris_image']) || $toBool($request->input('remove_qris_image'), false)) {
            $deleteOldQrisIfOwned($newConfig['qris_image_path'] ?? null);
            $newConfig['qris_image_path'] = null;
            $newConfig['qris_raw_payload'] = null;
            $newConfig['qris_statis_enabled'] = false;
            $newConfig['is_dynamic_qris_enabled'] = false;
        }

        // Scoped folder on private local disk for store / branch QRIS
        $folder = 'qris';

        // Handle QR image file upload
        if ($request->hasFile('qris_image')) {
            $file = $request->file('qris_image');
            $bytes = file_get_contents($file->getRealPath());
            $ext = $this->validateQrisImageBytes(
                $bytes === false ? '' : $bytes,
                'qris_image',
                $file->getClientOriginalExtension()
            );
            $filename = $branch
                ? sprintf('%d_qris_%d.%s', $branch->id, time(), $ext)
                : sprintf('biz_%d_qris_%d.%s', $business->id, time(), $ext);
            $newPath = $folder . '/' . $filename;
            Storage::disk('local')->put($newPath, $bytes);
            $absolutePath = Storage::disk('local')->path($newPath);

            $rawPayload = $qrisService->decodeQrisImage($absolutePath);

            if (!$rawPayload || !$qrisService->isValidQrisPayload($rawPayload)) {
                Storage::disk('local')->delete($newPath);
                return response()->json([
                    'success' => false,
                    'message' => 'Gambar tidak valid atau barcode QRIS tidak terdeteksi.',
                    'errors' => [
                        'qris_image' => ['Gambar tidak valid atau barcode QRIS tidak terdeteksi.'],
                    ],
                ], 422);
            }

            $deleteOldQrisIfOwned($newConfig['qris_image_path'] ?? null, $newPath);

            $newConfig['qris_image_path'] = $newPath;
            $newConfig['qris_raw_payload'] = $rawPayload;
        } elseif (!empty($validated['qris_image_base64'])) {
            $photoData = trim((string) $validated['qris_image_base64']);
            $declaredExt = null;
            if (str_starts_with(strtolower($photoData), 'data:')) {
                if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/is', $photoData, $matches)) {
                    throw ValidationException::withMessages([
                        'qris_image_base64' => ['Format gambar QRIS tidak valid. Gunakan JPG, PNG, atau WEBP.'],
                    ]);
                }
                $declaredExt = strtolower($matches[1]);
                $photoData = $matches[2];
            }

            $decoded = base64_decode(preg_replace('/\s+/', '', $photoData), true);
            if ($decoded === false) {
                throw ValidationException::withMessages([
                    'qris_image_base64' => ['Data gambar QRIS base64 tidak valid.'],
                ]);
            }

            $ext = $this->validateQrisImageBytes($decoded, 'qris_image_base64', $declaredExt);
            $filename = $branch
                ? sprintf('%d_qris_%d.%s', $branch->id, time(), $ext)
                : sprintf('biz_%d_qris_%d.%s', $business->id, time(), $ext);
            $newPath = $folder . '/' . $filename;
            Storage::disk('local')->put($newPath, $decoded);
            $absolutePath = Storage::disk('local')->path($newPath);

            $rawPayload = $qrisService->decodeQrisImage($absolutePath);

            if (!$rawPayload || !$qrisService->isValidQrisPayload($rawPayload)) {
                Storage::disk('local')->delete($newPath);
                return response()->json([
                    'success' => false,
                    'message' => 'Gambar tidak valid atau barcode QRIS tidak terdeteksi.',
                    'errors' => [
                        'qris_image' => ['Gambar tidak valid atau barcode QRIS tidak terdeteksi.'],
                    ],
                ], 422);
            }

            $deleteOldQrisIfOwned($newConfig['qris_image_path'] ?? null, $newPath);

            $newConfig['qris_image_path'] = $newPath;
            $newConfig['qris_raw_payload'] = $rawPayload;
        } elseif (!empty($validated['qris_raw_payload'])) {
            if ($qrisService->isValidQrisPayload($validated['qris_raw_payload'])) {
                $newConfig['qris_raw_payload'] = $validated['qris_raw_payload'];
            }
        }

        // Handle static & dynamic QRIS guards after upload / removal
        $hasImageAfterMutation = !empty($newConfig['qris_image_path']);
        if (!empty($newConfig['qris_statis_enabled']) && !$hasImageAfterMutation) {
            if ($request->hasAny(['qris_statis_enabled', 'static_qris', 'is_qris_enabled', 'qris_enabled'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unggah gambar barcode QRIS terlebih dahulu untuk mengaktifkan pembayaran QRIS.',
                    'errors' => [
                        'qris_statis_enabled' => ['Unggah gambar barcode QRIS terlebih dahulu untuk mengaktifkan pembayaran QRIS.'],
                    ],
                ], 422);
            }
            $newConfig['qris_statis_enabled'] = false;
        }

        // Handle is_dynamic_qris_enabled toggle guard
        if (isset($validated['is_dynamic_qris_enabled']) || $request->hasAny(['dynamic_qris', 'dynamic_qris_enabled'])) {
            $isDyn = (bool) ($validated['is_dynamic_qris_enabled']
                ?? $request->input('dynamic_qris_enabled')
                ?? $request->input('dynamic_qris'));
            if ($isDyn && (!$hasImageAfterMutation || empty($newConfig['qris_raw_payload']))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unggah gambar QRIS statis terlebih dahulu untuk mengaktifkan QRIS Dinamis.',
                    'errors' => [
                        'is_dynamic_qris_enabled' => ['Unggah gambar QRIS statis terlebih dahulu untuk mengaktifkan QRIS Dinamis.'],
                    ],
                ], 422);
            }
            $newConfig['is_dynamic_qris_enabled'] = $isDyn;
        } elseif (!$hasImageAfterMutation) {
            $newConfig['is_dynamic_qris_enabled'] = false;
        }

        // Persist to database
        if ($branch) {
            $branch->update([
                'payment_methods_config_override' => $newConfig,
                'qris_raw_payload' => $newConfig['qris_raw_payload'] ?? null,
                'is_dynamic_qris_enabled' => $newConfig['is_dynamic_qris_enabled'] ?? false,
            ]);
        } else {
            $business->update([
                'payment_methods_config' => $newConfig,
                'qris_raw_payload' => $newConfig['qris_raw_payload'] ?? null,
                'is_dynamic_qris_enabled' => $newConfig['is_dynamic_qris_enabled'] ?? false,
            ]);
        }

        // Cache Eviction: Purge cached records strictly before returning
        self::purgeCache($business->id, $branchId);

        AuditLogService::log(
            $request->user(),
            'payment_settings.updated',
            'Business',
            $business->slug,
            [
                'branch_id' => $branchId,
                'ewallet_enabled' => $newConfig['ewallet_enabled'] ?? null,
                'qris_statis_enabled' => $newConfig['qris_statis_enabled'] ?? null,
                'is_dynamic_qris_enabled' => $newConfig['is_dynamic_qris_enabled'] ?? null,
                'has_qris_image' => !empty($newConfig['qris_image_path']),
                'has_qris_payload' => !empty($newConfig['qris_raw_payload']),
            ]
        );

        $freshBusiness = $business->fresh();
        $freshData = $this->formatSettingsData($freshBusiness, $branchId);
        $freshData['is_owner_or_admin'] = $this->checkIsOwnerOrAdmin($request, $freshBusiness);

        return response()->json([
            'success' => true,
            'data' => $freshData,
        ]);
    }

    /**
     * Dedicated endpoint for QRIS image upload.
     */
    public function uploadQrisImage(Request $request): JsonResponse
    {
        $appRequest = app(PaymentSettingRequest::class);
        return $this->updateSettings($appRequest);
    }

    /**
     * Stream static QRIS image securely.
     */
    public function getQrisImage(Request $request): Response
    {
        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $contextBusinessId = $tenantContext->getBusinessId();
        $requestedBusinessId = $request->query('business_id');
        $branchId = $request->query('branch_id');

        $businessId = $contextBusinessId;
        if (!$businessId && $user?->isSuperAdmin()) {
            $businessId = $requestedBusinessId ? (int) $requestedBusinessId : null;
        }

        if (!$businessId) {
            return response()->json(['message' => 'Akses ditolak. Konteks bisnis tidak valid.'], 403);
        }

        if ($requestedBusinessId && (int) $requestedBusinessId !== (int) $businessId && !$user?->isSuperAdmin()) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke QRIS bisnis lain.'], 403);
        }

        if ($user && !$user->isSuperAdmin()) {
            $hasMembership = \App\Models\BusinessMember::where('business_id', $businessId)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->exists();
            $hasLegacyAffiliate = $user->affiliate_id
                ? Affiliate::withoutGlobalScopes()
                    ->where('id', $user->affiliate_id)
                    ->where('business_id', $businessId)
                    ->exists()
                : false;

            if (!$hasMembership && !$hasLegacyAffiliate) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke bisnis ini.'], 403);
            }
        }

        $business = Business::find($businessId);

        if (!$business) {
            return response()->json(['message' => 'Bisnis tidak ditemukan.'], 404);
        }

        $resolvedBranchId = null;
        if ($branchId) {
            $branch = Affiliate::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->find((int) $branchId);
            if (!$branch) {
                return response()->json(['message' => 'Cabang tidak ditemukan pada bisnis ini.'], 404);
            }
            if ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int) $branch->id)) {
                return response()->json(['message' => 'Anda tidak memiliki akses ke QRIS cabang lain.'], 403);
            }
            $resolvedBranchId = $branch->id;
        } elseif ($tenantContext->isBranchRestricted()) {
            $resolvedBranchId = $tenantContext->getBranchId();
        }

        $config = $business->getPaymentMethodsConfig($resolvedBranchId);
        $path = $config['qris_image_path'] ?? null;

        if ($path) {
            $disk = Storage::disk('local')->exists($path)
                ? 'local'
                : (Storage::disk('public')->exists($path) ? 'public' : null);

            if ($disk !== null) {
                $fullPath = Storage::disk($disk)->path($path);
                $info = @getimagesize($fullPath);
                $mime = match ($info[2] ?? null) {
                    IMAGETYPE_JPEG => 'image/jpeg',
                    IMAGETYPE_PNG => 'image/png',
                    IMAGETYPE_WEBP => 'image/webp',
                    default => null,
                };

                if ($mime === null) {
                    return response()->json(['message' => 'Gambar QRIS tidak valid.'], 422);
                }

                return response()->file($fullPath, [
                    'Content-Type' => $mime,
                    'Content-Disposition' => 'inline',
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'no-cache, private, must-revalidate',
                ]);
            }
        }

        return response()->json(['message' => 'Gambar QRIS tidak ditemukan.'], 404);
    }

    /**
     * Verify real binary image bytes (JPG/PNG/WEBP, max 5MB) and derive safe extension.
     */
    protected function validateQrisImageBytes(string $bytes, string $field, ?string $declaredExt = null): string
    {
        if ($declaredExt !== null && $declaredExt !== '' && !in_array(strtolower($declaredExt), ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw ValidationException::withMessages([
                $field => ['Format gambar tidak diizinkan. Gunakan JPG, PNG, atau WEBP.'],
            ]);
        }

        if ($bytes === '' || strlen($bytes) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages([
                $field => ['Ukuran gambar tidak valid atau melebihi batas maksimal 5MB.'],
            ]);
        }

        $info = @getimagesizefromstring($bytes);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };

        if ($ext === null) {
            throw ValidationException::withMessages([
                $field => ['File bukan gambar yang valid (JPG, PNG, atau WEBP).'],
            ]);
        }

        return $ext;
    }
}
