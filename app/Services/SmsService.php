<?php

namespace App\Services;

use App\Models\SmsLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

class SmsService
{
    private const ENDPOINT = 'https://apisms.beem.africa/v1/send';

    /**
     * Send one message to many recipients via Beem Africa, logging every
     * recipient (sent/failed/invalid) for an audit trail. Beem's send
     * response is a single aggregate result for the whole batch, not
     * per-number — so every valid number is logged with the same outcome.
     *
     * @param  array  $recipients  [['phone' => '0712345678', 'name' => 'Jane Doe'], ...]
     * @param  ?string  $dedupeKey  stored on every log row so automatic messages can be sent once per event
     * @return array{batch_id: string, sent: int, invalid: int, failed: int, error: ?string}
     */
    public function sendBulk(array $recipients, string $message, string $category, ?string $dedupeKey = null): array
    {
        $batchId = (string) Str::uuid();
        $senderId = Auth::id();

        $valid = [];
        $invalidCount = 0;

        foreach ($recipients as $r) {
            $normalized = $this->normalizePhone($r['phone'] ?? '');
            if (! $normalized) {
                SmsLog::create([
                    'batch_id' => $batchId,
                    'category' => $category,
                    'dedupe_key' => $dedupeKey,
                    'recipient_name' => $r['name'] ?? null,
                    'recipient_phone' => $r['phone'] ?? '',
                    'message' => $message,
                    'status' => 'invalid',
                    'error_message' => 'Not a valid Tanzanian phone number',
                    'sent_by' => $senderId,
                ]);
                $invalidCount++;
                continue;
            }
            $valid[] = ['normalized' => $normalized, 'name' => $r['name'] ?? null, 'raw' => $r['phone']];
        }

        if (empty($valid)) {
            return ['batch_id' => $batchId, 'sent' => 0, 'invalid' => $invalidCount, 'failed' => 0, 'error' => null];
        }

        [$apiKey, $secretKey, $sourceAddr] = [
            config('services.beem.api_key'),
            config('services.beem.secret_key'),
            $this->senderId(),
        ];

        if (! $apiKey || ! $secretKey) {
            foreach ($valid as $v) {
                $this->logResult($batchId, $category, $v, $message, 'failed', null, 'SMS gateway not configured (missing BEEM_API_KEY/BEEM_SECRET_KEY)', $senderId, $dedupeKey);
            }
            return ['batch_id' => $batchId, 'sent' => 0, 'invalid' => $invalidCount, 'failed' => count($valid), 'error' => 'SMS gateway not configured'];
        }

        try {
            // Asked exactly like the school website's sender, which works
            // with the same keys: JSON answers, a short wait to connect.
            $post = fn () => Http::withBasicAuth($apiKey, $secretKey)
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post(self::ENDPOINT, [
                    'source_addr' => $sourceAddr,
                    'schedule_time' => '',
                    'encoding' => 0,
                    'message' => $message,
                    'recipients' => collect($valid)->values()->map(fn($v, $i) => [
                        'recipient_id' => $i + 1,
                        'dest_addr' => $v['normalized'],
                    ])->all(),
                ]);

            // When the server could not even look up or connect to Beem
            // (a passing network or DNS problem), Beem never got the message:
            // wait a little and try again. Any other failure is not retried,
            // so a message Beem may have received is never sent twice.
            $waits = self::RETRY_WAITS;
            while (true) {
                try {
                    $response = $post();
                    break;
                } catch (ConnectionException $e) {
                    if ($waits === [] || ! self::neverReached($e->getMessage())) {
                        throw $e;
                    }
                    Sleep::for(array_shift($waits))->seconds();
                }
            }

            $body = (array) ($response->json() ?? []);
            $success = $response->successful() && (($body['successful'] ?? false) === true || (int) ($body['code'] ?? 0) === 100);
            $status = $success ? 'sent' : 'failed';
            $error = $success ? null : self::explain($response, (string) $sourceAddr);
            $requestId = $body['request_id'] ?? null;

            foreach ($valid as $v) {
                $this->logResult($batchId, $category, $v, $message, $status, $requestId, $error, $senderId, $dedupeKey);
            }

            return [
                'batch_id' => $batchId,
                'sent' => $success ? count($valid) : 0,
                'invalid' => $invalidCount,
                'failed' => $success ? 0 : count($valid),
                'error' => $error,
            ];
        } catch (\Throwable $e) {
            foreach ($valid as $v) {
                $this->logResult($batchId, $category, $v, $message, 'failed', null, $e->getMessage(), $senderId, $dedupeKey);
            }
            return ['batch_id' => $batchId, 'sent' => 0, 'invalid' => $invalidCount, 'failed' => count($valid), 'error' => $e->getMessage()];
        }
    }

    /** Seconds to wait before each new try when Beem could not be reached at all. */
    public const RETRY_WAITS = [2, 5];

    /**
     * Whether a send failed before reaching Beem: the server could not look
     * up apisms.beem.africa or connect to it (cURL 6 or 7, or a lookup or
     * connection timeout, e.g. "cURL error 28: Resolving timed out after
     * 5000 milliseconds"). Beem never got such a message, so sending it
     * again cannot text anyone twice.
     */
    public static function neverReached(?string $error): bool
    {
        return (bool) preg_match('/cURL error [67]:|Resolving timed out|Connection timed out|Could not resolve host|Failed to connect/i', (string) $error);
    }

    /**
     * What Beem said went wrong, with what to do for the common cases. Beem
     * answers {code, message}, sometimes inside "data"; a sender name that
     * is not Active on the keys' Beem account is the usual reason a send
     * fails while the credit still reads fine.
     */
    public static function explain(Response $response, string $sender): string
    {
        $body = (array) ($response->json() ?? []);
        $code = (int) (data_get($body, 'code') ?? data_get($body, 'data.code') ?? 0);
        $message = data_get($body, 'message') ?? data_get($body, 'data.message') ?? data_get($body, 'error');
        $message = is_string($message) && trim($message) !== '' ? trim($message) : null;

        $advice = match ($code) {
            111, 121 => "The sender name {$sender} is not active on this Beem account. In Beem open SMS > Sender IDs: use a name that shows Active there (SMS > Automatic SMS > Sender name, or BEEM_SENDER_ID in .env).",
            102      => 'There is not enough SMS credit on Beem. Buy more credit on engage.beem.africa.',
            101, 115 => 'The phone number was not accepted.',
            120      => 'The Beem API key or secret in the server\'s .env file is wrong.',
            default  => null,
        };

        if ($message === null) {
            $raw = trim((string) preg_replace('/\s+/', ' ', strip_tags($response->body())));
            $message = 'Beem answered with HTTP ' . $response->status() . ($raw !== '' ? ': ' . Str::limit($raw, 150) : '.');
        }

        return trim(rtrim($message, '.') . ($code ? " (Beem code {$code}, sender {$sender})" : " (sender {$sender})") . '. ' . ($advice ?? ''));
    }

    public function sendSingle(string $phone, string $message, string $category = 'custom', ?string $name = null, ?string $dedupeKey = null): array
    {
        return $this->sendBulk([['phone' => $phone, 'name' => $name]], $message, $category, $dedupeKey);
    }

    /**
     * The open school's own sender name (SMS → Automatic SMS), else the
     * server's BEEM_SENDER_ID. Beem sends only from a sender name that shows
     * Active on the same Beem account as the keys.
     */
    public function senderId(): ?string
    {
        $school = app()->bound('currentSchool') ? app('currentSchool') : null;

        return ($school?->sms_settings['sender_id'] ?? null) ?: config('services.beem.sender_id');
    }

    public function isConfigured(): bool
    {
        return (bool) (config('services.beem.api_key') && config('services.beem.secret_key'));
    }

    private function logResult(string $batchId, string $category, array $v, string $message, string $status, ?string $requestId, ?string $error, ?int $senderId, ?string $dedupeKey = null): void
    {
        SmsLog::create([
            'batch_id' => $batchId,
            'category' => $category,
            'dedupe_key' => $dedupeKey,
            'recipient_name' => $v['name'],
            'recipient_phone' => $v['normalized'],
            'message' => $message,
            'status' => $status,
            'provider_request_id' => $requestId,
            'error_message' => $error,
            'sent_by' => $senderId,
        ]);
    }

    /**
     * Tanzanian numbers only, normalized to Beem's expected 255XXXXXXXXX
     * format. Returns null for anything unrecognizable — test/seed data in
     * this app includes garbage values ("3343", "76r7r7") that must never
     * reach the paid API.
     */
    public function normalizePhone(?string $raw): ?string
    {
        if (! $raw) return null;

        $digits = preg_replace('/\D+/', '', $raw);

        if (str_starts_with($digits, '255') && strlen($digits) === 12) {
            $number = $digits;
        } elseif (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $number = '255' . substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $number = '255' . $digits;
        } else {
            return null;
        }

        // Valid Tanzanian mobile prefixes after the 255 country code
        return preg_match('/^255(6|7)\d{8}$/', $number) ? $number : null;
    }
}
