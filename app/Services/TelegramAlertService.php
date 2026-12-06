<?php

namespace App\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class TelegramAlertService
{
    public function shouldReport(Throwable $e): bool
    {
        if (
            $e instanceof ValidationException ||
            $e instanceof AuthenticationException ||
            $e instanceof AuthorizationException ||
            $e instanceof ModelNotFoundException
        ) {
            return false;
        }

        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
            return false;
        }

        return true;
    }

    public function reportException(Throwable $e, ?Request $request = null): bool
    {
        if (! $this->shouldReport($e)) {
            return false;
        }

        if (! config('services.telegram_alerts.enabled')) {
            return false;
        }

        $token = trim((string) config('services.telegram_alerts.bot_token', ''));
        $chatId = trim((string) config('services.telegram_alerts.chat_id', ''));
        if ($token === '' || $chatId === '') {
            return false;
        }

        $dedupeKey = 'tg_err:' . md5(get_class($e) . '|' . $e->getFile() . '|' . $e->getLine());
        try {
            // Use file cache so database outages never break deduplication or silence alerts
            if (! Cache::store('file')->add($dedupeKey, true, now()->addMinutes(5))) {
                return false;
            }
        } catch (Throwable) {
            // Never let cache/filesystem failures silence 500 alerts
        }

        $message = $this->formatExceptionMessage($e, $request);

        try {
            $response = Http::connectTimeout(1)->timeout(2)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $message,
            ]);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{ok: bool, status: int|null, error: string|null}
     */
    public function sendTestAlert(): array
    {
        $token = trim((string) config('services.telegram_alerts.bot_token', ''));
        $chatId = trim((string) config('services.telegram_alerts.chat_id', ''));

        if ($token === '' || $chatId === '') {
            return [
                'ok' => false,
                'status' => null,
                'error' => 'TELEGRAM_ERROR_BOT_TOKEN or TELEGRAM_ERROR_CHAT_ID is not configured.',
            ];
        }

        $appName = (string) config('app.name', 'SewaKasir');
        $appEnv = (string) config('app.env', 'local');
        $timestamp = now('Asia/Jakarta')->format('Y-m-d H:i:s') . ' WIB';
        $enabledLabel = config('services.telegram_alerts.enabled') ? 'true' : 'false';

        $text = implode("\n", [
            "[TEST ALERT] {$appName} ({$appEnv})",
            "Telegram server error alerting is reachable.",
            "Enabled flag: {$enabledLabel}",
            "Time: {$timestamp}",
        ]);

        try {
            $response = Http::timeout(5)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
            ]);

            if ($response->successful()) {
                return [
                    'ok' => true,
                    'status' => $response->status(),
                    'error' => null,
                ];
            }

            return [
                'ok' => false,
                'status' => $response->status(),
                'error' => Str::limit($response->body(), 300),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function formatExceptionMessage(Throwable $e, ?Request $request = null): string
    {
        $appName = (string) config('app.name', 'SewaKasir');
        $appEnv = (string) config('app.env', 'local');
        $exceptionClass = get_class($e);
        $errorMessage = $this->sanitizeExceptionMessage($e);
        $location = $e->getFile() . ':' . $e->getLine();

        $method = $request?->method() ?? 'CLI';
        // Strip query string parameters so tokens/PII in URLs are never sent to Telegram
        $url = $request?->url() ?? 'console';

        $userId = $request?->user()?->id ?? 'guest';
        $businessId = $request?->header('X-Business-Id')
            ?? $request?->attributes->get('business_id')
            ?? '-';
        $timestamp = now('Asia/Jakarta')->format('Y-m-d H:i:s') . ' WIB';

        return implode("\n", [
            "[500 ERROR] {$appName} ({$appEnv})",
            "Exception: {$exceptionClass}",
            "Message: {$errorMessage}",
            "File: {$location}",
            "Request: {$method} {$url}",
            "User ID: {$userId} | Business ID: {$businessId}",
            "Time: {$timestamp}",
        ]);
    }

    protected function sanitizeExceptionMessage(Throwable $e): string
    {
        $raw = trim($e->getMessage());
        if ($raw === '') {
            return '(no message)';
        }

        // Strip SQL query + bound parameter dumps from QueryException or wrapped SQL errors
        $sanitized = preg_replace('/\s*\((?:Connection:[^)]*,\s*)?SQL:.*\)\s*$/is', '', $raw) ?? $raw;
        if ($e instanceof QueryException) {
            $sanitized = preg_replace('/Duplicate entry\s+\'[^\']*\'/i', "Duplicate entry '[REDACTED]'", $sanitized) ?? $sanitized;
        }

        // Strip emails, bearer tokens, inline credentials/PII key-value pairs, phones, and long IDs (NIK/card)
        $sanitized = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/(Bearer\s+)[A-Za-z0-9\-._~+\/=|]+/i', '$1[REDACTED]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/\b(password|passwd|pin|token|secret|authorization|api_key|nik|ktp|id_number|phone)\s*[:=]\s*["\']?[^\s,"\'&}\]]+["\']?/i', '$1=[REDACTED]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/(?<!\w)(?:\+?62|0)\d[\d\-\s]{8,14}\d(?!\w)/', '[REDACTED_PHONE]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/\b\d{12,20}\b/', '[REDACTED_ID]', $sanitized) ?? $sanitized;

        $sanitized = trim($sanitized);

        return Str::limit($sanitized !== '' ? $sanitized : '(no message)', 600);
    }
}
