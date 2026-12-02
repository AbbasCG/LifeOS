<?php

namespace App\Integrations\Emc;

use App\Integrations\Webhooks\PermanentWebhookException;
use App\Integrations\Webhooks\WebhookHandler;
use App\Models\IntegrationLink;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;

/**
 * Receives verified deliveries for endpoints with provider_key "emc" (the signature, timestamp and signed event_id were checked by the
 * receiver). Refuses, without retrying, anything that cannot be applied safely: an endpoint without an owner or account key, one that does not
 * require the signed event_id, or a payload that breaks the contract. Temporary errors (database, locks) propagate and are retried.
 */
class EmcWebhookHandler implements WebhookHandler
{
    public const PROVIDER = 'emc';

    public function __construct(private EmcTicketSync $sync) {}

    public function supports(string $providerKey): bool
    {
        return $providerKey === self::PROVIDER;
    }

    public function handle(WebhookEndpoint $endpoint, WebhookDelivery $delivery): void
    {
        if (! $endpoint->user_id || ! $endpoint->account_key) {
            throw new PermanentWebhookException('This EMC endpoint has no owner or account key.', 'internal_error');
        }
        if (! $endpoint->require_event_id) {
            throw new PermanentWebhookException('EMC endpoints must require a signed event_id.', 'internal_error');
        }
        if ($delivery->payload === null) {
            throw new PermanentWebhookException('The delivery has no payload.', 'internal_error');
        }
        $owner = User::find($endpoint->user_id);
        if (! $owner) {
            throw new PermanentWebhookException('The endpoint owner no longer exists.', 'owner_missing');
        }
        if ($endpoint->isEmcV2()) {
            // A V2 endpoint accepts only schema_version 2 (ticket.sync): a V1 body can never apply here (schema_unsupported, permanent).
            // ticket.sync itself is applied by the V2 parser (PR-4). Until then it fails as temporary_failure, which keeps the payload so a
            // redelivery or lifeos:webhooks:retry processes it once PR-4 is deployed: an endpoint created early loses nothing.
            $body = json_decode($delivery->payload, true, 64);
            if (is_array($body) && ($body['schema_version'] ?? null) === 2) {
                throw new PermanentWebhookException('ticket.sync is not applied yet.', 'temporary_failure');
            }
            throw new PermanentWebhookException('Only schema_version 2 is accepted on this endpoint.', 'schema_unsupported');
        }
        $event = EmcTicketEvent::fromJson($delivery->payload, $delivery->delivery_id, $owner->timezone());
        $outcome = $this->sync->apply($endpoint, $event);
        // The public result (V2 contract 7.3, 7.4); the link row is locked by apply(), so its version is the one just committed with it.
        $delivery->forceFill([
            'outcome' => $outcome === 'stale' ? 'stale_ignored' : 'applied',
            'event_version' => $event->version,
            'applied_version' => IntegrationLink::where('user_id', $endpoint->user_id)->where('source', EmcTicketSync::SOURCE)
                ->where('account_key', $endpoint->account_key)->where('external_id', $event->externalId)->value('version'),
        ]);
    }
}
