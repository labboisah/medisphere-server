<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class BusinessSyncDelivery
{
    private const MAX_ATTEMPTS = 10;

    public function __construct(private readonly OperationalSyncEndpoint $endpoint) {}

    public function deliverNext(string $url, string $credential): string
    {
        if (! $this->endpoint->isAllowed($url) || strlen($credential) > 512
            || ! preg_match('/\A[\x21-\x7e]+\z/', $credential)) {
            throw new \InvalidArgumentException('A permitted business sync endpoint and credential are required.');
        }

        $lease = DB::transaction(function (): object|string|null {
            $row = DB::table('business_sync_outbox')->whereNull('acknowledged_at')->orderBy('sequence')->lockForUpdate()->first();
            if ($row && $row->status === 'failed') {
                return 'blocked';
            }
            if (! $row || ($row->next_attempt_at && Carbon::parse($row->next_attempt_at)->isFuture())
                || ($row->lease_expires_at && Carbon::parse($row->lease_expires_at)->isFuture())) {
                return null;
            }
            $row->lease_token = (string) Str::uuid();
            DB::table('business_sync_outbox')->where('id', $row->id)->update([
                'lease_token' => $row->lease_token, 'lease_expires_at' => now()->addSeconds(60),
                'attempts' => $row->attempts + 1, 'updated_at' => now(),
            ]);

            return $row;
        });
        if (! $lease) {
            return 'idle';
        }
        if ($lease === 'blocked') {
            return 'blocked';
        }

        try {
            $response = Http::acceptJson()->asJson()->withToken($credential)->withOptions(['allow_redirects' => false])
                ->connectTimeout(5)->timeout(20)
                ->post($url, ['event' => [
                    'event_id' => $lease->id,
                    'sequence' => (int) $lease->sequence,
                    'occurred_at' => Carbon::parse($lease->occurred_at, 'UTC')->format('Y-m-d\TH:i:s\Z'),
                    'payload_json' => $lease->payload_json,
                    'payload_sha256' => $lease->payload_sha256,
                ]]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            $response = null;
        }

        if ($response && $response->successful()) {
            $body = $response->json();
            $status = is_array($body) && ($body['event_id'] ?? null) === $lease->id
                && in_array($body['status'] ?? null, ['accepted', 'duplicate'], true)
                    ? 'acknowledged'
                    : 'retry';
            $code = $status === 'acknowledged' ? (string) $body['status'] : 'invalid_acknowledgement';
        } elseif (! $response || $response->status() === 429 || $response->status() >= 500 || $response->status() === 408) {
            $status = 'retry';
            $code = 'remote_unavailable';
        } else {
            $status = 'failed';
            $code = 'remote_rejected';
        }

        $attempt = (int) $lease->attempts + 1;
        if ($status === 'retry' && $attempt >= self::MAX_ATTEMPTS) {
            $status = 'failed';
        }
        $updated = DB::table('business_sync_outbox')->where('id', $lease->id)->where('lease_token', $lease->lease_token)
            ->update([
                'status' => $status,
                'lease_token' => null,
                'lease_expires_at' => null,
                'last_error_code' => $status === 'acknowledged' ? null : $code,
                'acknowledged_at' => $status === 'acknowledged' ? now() : null,
                'next_attempt_at' => $status === 'retry'
                    ? now()->addSeconds(min(3600, 30 * (2 ** min($attempt - 1, 7))) + random_int(0, 30))
                    : null,
                'updated_at' => now(),
            ]);

        return $updated === 1 ? $status : 'lease_lost';
    }
}
