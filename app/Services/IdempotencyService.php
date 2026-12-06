<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class IdempotencyService
{
    public const DEFAULT_TTL_SECONDS = 300;

    /**
     * Extract a normalized idempotency key from header or request body.
     */
    public static function resolveKey(Request $request): ?string
    {
        $raw = $request->header('X-Idempotency-Key') ?? $request->input('idempotency_key');
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        return substr($trimmed, 0, 128);
    }

    /**
     * Build the tenant-scoped cache key. With a scope it is endpoint-specific.
     */
    public static function cacheKey(?int $businessId, string $key, ?string $scope = null): string
    {
        $tenantPart = $businessId && $businessId > 0 ? (string) $businessId : 'global';
        $scopePart = $scope !== null && $scope !== ''
            ? ':s:' . substr(hash('sha256', $scope), 0, 16)
            : '';

        return "idempotency:{$tenantPart}{$scopePart}:{$key}";
    }

    /**
     * Guard a critical mutation with atomic Cache::add deduplication (300s TTL).
     *
     * - Replays the cached 2xx response (HTTP 200 + `is_idempotent: true`) if already completed.
     * - Returns HTTP 409 if an identical request is concurrently in-flight.
     * - Releases the lock on 4xx/5xx or thrown exceptions so users can correct errors and retry.
     */
    public static function execute(
        Request $request,
        ?int $businessId,
        string $scope,
        callable $callback,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): JsonResponse {
        $key = self::resolveKey($request);
        if ($key === null) {
            return $callback();
        }

        // The registration key is not scope-specific so a reused key from another
        // endpoint is detected and rejected instead of replayed as a different transaction.
        // shortcut: fingerprint lives only for the TTL; persist it if replay protection must outlive the cache.
        $registrationKey = self::cacheKey($businessId, $key);
        $responseKey = self::cacheKey($businessId, $key, $scope) . ':response';
        $fingerprint = self::fingerprint($request);

        $registration = Cache::get($registrationKey);
        if (is_array($registration)) {
            return self::resolveExistingRegistration($registration, $responseKey, $scope, $fingerprint);
        }

        // Atomic reservation via Cache::add (prevents race conditions & double charges)
        $acquired = Cache::add($registrationKey, [
            'scope' => $scope,
            'fingerprint' => $fingerprint,
            'started_at' => now()->toIso8601String(),
        ], $ttlSeconds);

        if (!$acquired) {
            $registration = Cache::get($registrationKey);
            if (is_array($registration)) {
                return self::resolveExistingRegistration($registration, $responseKey, $scope, $fingerprint);
            }

            return self::inProgressResponse();
        }

        try {
            /** @var JsonResponse $response */
            $response = $callback();

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                $body = $response->getData(true);
                Cache::put($responseKey, [
                    'status' => $status,
                    'body' => $body,
                    'fingerprint' => $fingerprint,
                ], $ttlSeconds);
            } else {
                // Release on 4xx/5xx so legitimate corrections/retries can proceed
                Cache::forget($registrationKey);
                Cache::forget($responseKey);
            }

            return $response;
        } catch (\Throwable $e) {
            Cache::forget($registrationKey);
            Cache::forget($responseKey);
            throw $e;
        }
    }

    /**
     * Replay only when the same endpoint and payload produced the cached response.
     */
    private static function resolveExistingRegistration(
        array $registration,
        string $responseKey,
        string $scope,
        string $fingerprint
    ): JsonResponse {
        $registeredScope = $registration['scope'] ?? null;
        $registeredFingerprint = $registration['fingerprint'] ?? null;

        $scopeMismatch = $registeredScope !== null && $registeredScope !== $scope;
        $payloadMismatch = $registeredFingerprint !== null && $registeredFingerprint !== $fingerprint;

        if ($scopeMismatch || $payloadMismatch) {
            return response()->json([
                'success' => false,
                'message' => 'Kunci idempotensi sudah digunakan untuk permintaan yang berbeda.',
                'code' => 'IDEMPOTENCY_PAYLOAD_MISMATCH',
            ], 409);
        }

        $cached = Cache::get($responseKey);
        if (is_array($cached) && isset($cached['body'])) {
            return self::buildReplayResponse($cached['body']);
        }

        return self::inProgressResponse();
    }

    private static function inProgressResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Transaksi yang sama sedang diproses. Mohon tunggu beberapa saat.',
            'code' => 'IDEMPOTENCY_IN_PROGRESS',
        ], 409);
    }

    /**
     * Canonical request fingerprint: method + path + normalized body (idempotency key excluded).
     */
    private static function fingerprint(Request $request): string
    {
        $payload = $request->except(array_merge(
            ['_token', 'idempotency_key'],
            array_keys($request->allFiles())
        ));

        $normalize = function ($value) use (&$normalize) {
            if (!is_array($value)) {
                return $value;
            }
            if (array_is_list($value)) {
                return array_map($normalize, $value);
            }
            ksort($value);
            foreach ($value as $key => $item) {
                $value[$key] = $normalize($item);
            }
            return $value;
        };

        return hash('sha256', $request->method() . '|' . $request->path() . '|' . json_encode(
            $normalize($payload),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
    }

    /**
     * Format an idempotent replay response consistently with existing API contracts.
     */
    private static function buildReplayResponse(mixed $body): JsonResponse
    {
        if (is_array($body)) {
            $body['is_idempotent'] = true;
            if (isset($body['data']) && is_array($body['data']) && !array_is_list($body['data'])) {
                $body['data']['is_idempotent'] = true;
            }
        }

        return response()->json($body, 200)
            ->header('X-Idempotent-Replay', 'true');
    }
}
