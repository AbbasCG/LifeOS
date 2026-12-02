<?php

namespace App\Integrations\Webhooks;

use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Str;

class WebhookEndpointService
{
    /**
     * The secret is returned once; only its encrypted form is stored. With $requireEventId every delivery must carry a signed "event_id" in its
     * JSON body equal to X-LifeOS-Delivery (see WebhookController); new connectors should turn it on. $accountKey names the external account
     * the endpoint receives for (unique per owner and provider).
     *
     * @return array{endpoint: WebhookEndpoint, secret: string}
     */
    public function create(string $providerKey, ?User $owner, string $name, bool $requireEventId = false, ?string $accountKey = null): array
    {
        $secret = self::newSecret();
        $endpoint = WebhookEndpoint::create(['public_id' => (string) Str::uuid(), 'provider_key' => $providerKey, 'user_id' => $owner?->id, 'name' => mb_substr($name, 0, 120), 'secret' => $secret, 'require_event_id' => $requireEventId, 'account_key' => $accountKey]);

        return ['endpoint' => $endpoint, 'secret' => $secret];
    }

    /**
     * New secret now; the old one keeps verifying for the overlap window. Returns the new secret (shown once).
     */
    public function rotate(WebhookEndpoint $endpoint): string
    {
        $secret = self::newSecret();
        $endpoint->forceFill([
            'previous_secret' => $endpoint->secret,
            'previous_secret_expires_at' => now()->addHours((int) config('integrations.webhooks.secret_overlap_hours', 24)),
            'secret' => $secret,
        ])->save();

        return $secret;
    }

    /** The previous secret stops verifying now (V2 contract 10.5), e.g. once the sender confirmed the new one through Ping. */
    public function revokePrevious(WebhookEndpoint $endpoint): void
    {
        $endpoint->forceFill(['previous_secret' => null, 'previous_secret_expires_at' => null])->save();
    }

    /**
     * Delete deliveries (and their stored payloads) older than the retention period: retention_days, or for a provider listed in
     * retention_days_by_provider its own period, applied to that provider's V2 endpoints only (min_schema_version >= 2).
     */
    public function prune(): int
    {
        $v2 = fn (string $provider) => WebhookEndpoint::select('id')->where('provider_key', $provider)->where('min_schema_version', '>=', 2);
        $own = (array) config('integrations.webhooks.retention_days_by_provider', []);
        $deleted = WebhookDelivery::where('received_at', '<', now()->subDays((int) config('integrations.webhooks.retention_days', 7)))
            ->when($own !== [], fn ($q) => $q->whereNotIn('webhook_endpoint_id', WebhookEndpoint::select('id')
                ->whereIn('provider_key', array_map('strval', array_keys($own)))->where('min_schema_version', '>=', 2)))
            ->delete();
        foreach ($own as $provider => $days) {
            $deleted += WebhookDelivery::where('received_at', '<', now()->subDays((int) $days))->whereIn('webhook_endpoint_id', $v2((string) $provider))->delete();
        }

        return $deleted;
    }

    /** Days a delivery of this endpoint is kept: its provider's own period for a V2 endpoint, otherwise retention_days. */
    public static function retentionDays(WebhookEndpoint $endpoint): int
    {
        $own = (array) config('integrations.webhooks.retention_days_by_provider', []);
        if ((int) $endpoint->min_schema_version >= 2 && isset($own[$endpoint->provider_key])) {
            return (int) $own[$endpoint->provider_key];
        }

        return (int) config('integrations.webhooks.retention_days', 7);
    }

    /**
     * Empty the stored payload of failed deliveries older than failed_payload_days_by_provider (V2 endpoints of that provider only), in
     * batches. The row stays (its status is still reported); the payload can no longer be retried, the sender sends the event again.
     */
    public function purgeFailedPayloads(int $batch = 500): int
    {
        $purged = 0;
        foreach ((array) config('integrations.webhooks.failed_payload_days_by_provider', []) as $provider => $days) {
            $endpoints = WebhookEndpoint::select('id')->where('provider_key', (string) $provider)->where('min_schema_version', '>=', 2);
            do {
                $ids = WebhookDelivery::whereIn('webhook_endpoint_id', $endpoints)->where('status', 'failed')->whereNotNull('payload')
                    ->where('received_at', '<', now()->subDays((int) $days))->orderBy('id')->limit($batch)->pluck('id');
                $count = $ids->isEmpty() ? 0 : WebhookDelivery::whereIn('id', $ids)->where('status', 'failed')->update(['payload' => null]);
                $purged += $count;
            } while ($ids->count() === $batch);
        }

        return $purged;
    }

    private static function newSecret(): string
    {
        return 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
