<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    /**
     * Search and list customers with identities and booking counts.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Customer::with(['identities'])->withCount('bookings');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhereHas('identities', function ($iq) use ($search) {
                      $iq->where('identity_number', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->has('is_blacklisted')) {
            $query->where('is_blacklisted', filter_var($request->is_blacklisted, FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = max(1, min(50, (int) $request->get('per_page', 20)));
        $customers = $query->orderBy('created_at', 'desc')->paginate($perPage);

        // Strip any legacy raw base64 blobs from list payloads; expose URL reference instead
        $customers->getCollection()->each(function ($customer) {
            if ($customer->relationLoaded('identities')) {
                $customer->identities->each(function ($identity) use ($customer) {
                    if (is_string($identity->file_path) && str_starts_with($identity->file_path, 'data:image')) {
                        $identity->file_path = null;
                    }
                    $identity->setAttribute(
                        'document_url',
                        !empty($identity->file_path)
                            ? url("/api/v1/customers/{$customer->id}/identity-document")
                            : null
                    );
                });
            }
        });

        return response()->json([
            'success' => true,
            'data' => $customers,
        ]);
    }

    /**
     * Quick lookup customer by phone number or NIK/identity number.
     * Used for auto-fill in direct counter rental wizard.
     */
    public function lookup(Request $request): JsonResponse
    {
        $request->validate([
            'query' => 'required|string|min:3',
        ]);

        $queryStr = trim($request->query('query'));

        $customer = Customer::with(['identities', 'bookings' => function ($bq) {
            $bq->latest()->take(3);
        }])
        ->withCount('bookings')
        ->where(function ($q) use ($queryStr) {
            $q->where('phone', $queryStr)
              ->orWhere('phone', 'like', "%{$queryStr}%")
              ->orWhereHas('identities', function ($iq) use ($queryStr) {
                  $iq->where('identity_number', $queryStr)
                    ->orWhere('identity_number', 'like', "%{$queryStr}%");
              });
        })
        ->first();

        if (!$customer) {
            return response()->json([
                'success' => true,
                'data' => null,
                'message' => 'Pelanggan tidak ditemukan.',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $customer,
        ]);
    }

    /**
     * Create or update customer record.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'required|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string',
            'identity_type' => 'nullable|in:KTP,SIM,KK,PASSPORT,KARTU_PELAJAR',
            'identity_number' => 'nullable|string|max:100',
            'identity_photo' => 'nullable',
        ]);

        $businessId = app(\App\Tenancy\TenantContext::class)->getBusinessId();

        $searchAttrs = ['phone' => $request->phone];
        if ($businessId) {
            $searchAttrs['business_id'] = $businessId;
        }

        $customer = Customer::firstOrCreate(
            $searchAttrs,
            [
                'name' => $request->name,
                'email' => $request->email,
                'address' => $request->address,
            ]
        );

        // Update details if customer existed
        $customer->update(array_filter([
            'name' => $request->name,
            'email' => $request->email,
            'address' => $request->address,
        ]));

        // Handle identity document if provided
        if ($request->filled('identity_number')) {
            $filePath = null;
            if ($request->hasFile('identity_photo')) {
                $filePath = $this->storeIdentityUploadedFile($request->file('identity_photo'), $customer->id, 'identity_photo');
            } elseif ($request->filled('identity_photo')) {
                $filePath = $this->saveIdentityPhoto((string) $request->input('identity_photo'), $customer->id, 'identity_photo');
            }

            CustomerIdentity::updateOrCreate(
                [
                    'customer_id' => $customer->id,
                    'identity_type' => $request->input('identity_type', 'KTP'),
                    'identity_number' => $request->identity_number,
                ],
                array_filter([
                    'file_path' => $filePath,
                    'is_verified' => true,
                ])
            );
        }

        $customer->load('identities');

        return response()->json([
            'success' => true,
            'message' => 'Data pelanggan berhasil disimpan.',
            'data' => $customer,
        ], 201);
    }

    /**
     * Upload or attach customer identity photo document.
     */
    public function uploadIdentityDocument(Request $request, int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);

        $request->validate([
            'identity_type' => 'nullable|in:KTP,SIM,KK,PASSPORT,KARTU_PELAJAR',
            'identity_number' => 'nullable|string|max:100',
            'photo' => $request->hasFile('photo')
                ? 'required|file|mimes:jpeg,jpg,png,webp|max:5120'
                : 'required|string',
        ]);

        $filePath = $request->hasFile('photo')
            ? $this->storeIdentityUploadedFile($request->file('photo'), $customer->id, 'photo')
            : $this->saveIdentityPhoto((string) $request->input('photo'), $customer->id, 'photo');

        $identityType = $request->input('identity_type', 'KTP');
        $identityNumber = $request->input('identity_number') ?? ('DOC-' . time());

        $identity = CustomerIdentity::updateOrCreate(
            [
                'customer_id' => $customer->id,
                'identity_type' => $identityType,
                'identity_number' => $identityNumber,
            ],
            [
                'file_path' => $filePath,
                'is_verified' => true,
            ]
        );

        AuditLogService::log(
            $request->user(),
            'customer_identity_uploaded',
            'customer_identities',
            $identity->id,
            ['customer_id' => $customer->id, 'file_path' => $filePath],
            null
        );

        return response()->json([
            'success' => true,
            'message' => 'Dokumen jaminan identitas berhasil diunggah.',
            'data' => $identity,
        ]);
    }

    /**
     * Toggle customer blacklist status with reason.
     */
    public function toggleBlacklist(Request $request, int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);
        $user = $request->user();
        $tenantContext = app(\App\Tenancy\TenantContext::class);
        $businessId = $customer->business_id ?? $tenantContext->getBusinessId();
        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->isAdmin()) : ($user && ($user->isSuperAdmin() || $user->isPlatformAdmin()));

        $request->validate([
            'is_blacklisted' => 'required|boolean',
            'blacklist_reason' => 'nullable|string',
        ]);

        if (!$isOwnerOrAdmin) {
            $isBlacklisting = $request->boolean('is_blacklisted');
            $managerPin = $request->input('manager_pin');
            $branchId = $tenantContext->getBranchId() ?? $user->affiliate_id;

            if (!$isBlacklisting) {
                \App\Services\ManagerPinVerificationService::verify(
                    $user,
                    $managerPin !== null ? (string) $managerPin : null,
                    $businessId ? (int) $businessId : null,
                    $branchId ? (int) $branchId : null,
                    'Pemulihan pelanggan dari daftar hitam memerlukan otorisasi PIN Manager.',
                    $request->ip(),
                    'CustomerBlacklist'
                );
            } else {
                $reason = $request->input('blacklist_reason');
                $hasValidReason = !empty($reason) && strlen(trim($reason)) >= 5;

                if (!$hasValidReason && empty($managerPin)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pencatatan daftar hitam oleh staf wajib menyertakan alasan keterangan yang jelas (minimal 5 karakter) atau otorisasi PIN Manager.',
                        'code' => 'BLACKLIST_REASON_REQUIRED',
                    ], 422);
                }

                if (!empty($managerPin)) {
                    \App\Services\ManagerPinVerificationService::verify(
                        $user,
                        (string) $managerPin,
                        $businessId ? (int) $businessId : null,
                        $branchId ? (int) $branchId : null,
                        'PIN Manager tidak valid.',
                        $request->ip(),
                        'CustomerBlacklist'
                    );
                }
            }
        }

        $before = [
            'is_blacklisted' => $customer->is_blacklisted,
            'blacklist_reason' => $customer->blacklist_reason,
        ];

        $customer->update([
            'is_blacklisted' => $request->boolean('is_blacklisted'),
            'blacklist_reason' => $request->boolean('is_blacklisted') ? $request->input('blacklist_reason', 'Ditandai oleh staf kasir.') : null,
        ]);

        AuditLogService::log(
            $request->user(),
            'customer_blacklist_updated',
            'customers',
            $customer->id,
            [
                'is_blacklisted' => $customer->is_blacklisted,
                'blacklist_reason' => $customer->blacklist_reason,
            ],
            $before
        );

        return response()->json([
            'success' => true,
            'message' => $customer->is_blacklisted ? 'Pelanggan berhasil dimasukkan ke daftar hitam.' : 'Pelanggan dipulihkan dari daftar hitam.',
            'data' => $customer,
        ]);
    }

    /**
     * Validate an uploaded identity file and store it on the private local disk.
     */
    protected function storeIdentityUploadedFile(\Illuminate\Http\UploadedFile $file, int $customerId, string $field = 'photo'): string
    {
        $bytes = file_get_contents($file->getRealPath());
        return $this->storeValidatedIdentityImage(
            $bytes === false ? '' : $bytes,
            $customerId,
            $field,
            $file->getClientOriginalExtension()
        );
    }

    /**
     * Decode, verify, and store a base64 identity image on the private local disk.
     */
    protected function saveIdentityPhoto(string $data, int $customerId, string $field = 'photo'): string
    {
        $trimmed = trim($data);
        $declaredExt = null;

        if (str_starts_with(strtolower($trimmed), 'data:')) {
            if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/is', $trimmed, $type)) {
                throw ValidationException::withMessages([
                    $field => ['Format gambar tidak diizinkan. Gunakan JPG, PNG, atau WEBP.'],
                ]);
            }
            $declaredExt = strtolower($type[1]);
            $trimmed = $type[2];
        }

        $decoded = base64_decode(preg_replace('/\s+/', '', $trimmed), true);
        if ($decoded === false) {
            throw ValidationException::withMessages([
                $field => ['Data gambar base64 tidak valid.'],
            ]);
        }

        return $this->storeValidatedIdentityImage($decoded, $customerId, $field, $declaredExt);
    }

    /**
     * Verify real binary image bytes (JPG/PNG/WEBP, max 5MB) and store on private local disk.
     */
    protected function storeValidatedIdentityImage(string $bytes, int $customerId, string $field, ?string $declaredExt = null): string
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
        $extension = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };

        if ($extension === null) {
            throw ValidationException::withMessages([
                $field => ['File bukan gambar yang valid (JPG, PNG, atau WEBP).'],
            ]);
        }

        $filename = 'id_' . $customerId . '_' . time() . '_' . Str::random(6) . '.' . $extension;
        $path = 'customer_identities/' . $filename;

        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    /**
     * Retrieve customer identity photo document securely under tenant authorization.
     */
    public function getIdentityDocument(Request $request, int $id): \Symfony\Component\HttpFoundation\Response
    {
        $customer = Customer::findOrFail($id);
        $identity = $customer->identities()->latest()->first();

        if (!$identity || empty($identity->file_path)) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen identitas pelanggan belum diunggah.',
            ], 404);
        }

        $disk = 'local';
        if (!Storage::disk('local')->exists($identity->file_path) && Storage::disk('public')->exists($identity->file_path)) {
            $disk = 'public'; // Backward compatibility for legacy uploads
        }

        if (!Storage::disk($disk)->exists($identity->file_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File dokumen fisik tidak ditemukan pada server.',
            ], 404);
        }

        $fullPath = Storage::disk($disk)->path($identity->file_path);
        $info = @getimagesize($fullPath);
        $mime = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
            default => null,
        };

        if ($mime === null) {
            return response()->json([
                'success' => false,
                'message' => 'File dokumen bukan gambar yang valid.',
            ], 422);
        }

        return response()->file($fullPath, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-cache, private, must-revalidate',
        ]);
    }
}
