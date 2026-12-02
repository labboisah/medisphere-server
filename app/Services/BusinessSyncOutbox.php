<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BusinessSyncOutbox
{
    /** @param array<string, mixed> $payload */
    public function publish(string $sourceType, string $sourceId, array $payload, string $occurredAt): bool
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);

        return DB::transaction(function () use ($sourceType, $sourceId, $json, $hash, $occurredAt): bool {
            DB::table('business_sync_source_states')->insertOrIgnore([
                'source_type' => $sourceType, 'source_id' => $sourceId, 'payload_sha256' => '',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $state = DB::table('business_sync_source_states')
                ->where('source_type', $sourceType)->where('source_id', $sourceId)->lockForUpdate()->first();
            if ($state->payload_sha256 === $hash) {
                return false;
            }

            DB::table('business_sync_sequences')->insertOrIgnore(['id' => 1, 'last_sequence' => 0]);
            $sequence = DB::table('business_sync_sequences')->where('id', 1)->lockForUpdate()->first();
            $next = (int) $sequence->last_sequence + 1;
            $now = now();
            DB::table('business_sync_outbox')->insert([
                'id' => (string) Str::uuid(),
                'sequence' => $next,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'payload_json' => $json,
                'payload_sha256' => $hash,
                'occurred_at' => $occurredAt,
                'status' => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('business_sync_sequences')->where('id', 1)->update(['last_sequence' => $next]);
            DB::table('business_sync_source_states')->where('source_type', $sourceType)->where('source_id', $sourceId)
                ->update(['payload_sha256' => $hash, 'updated_at' => $now]);

            return true;
        });
    }
}
