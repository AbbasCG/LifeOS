<?php

namespace App\Integrations\Webhooks;

use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;

/**
 * A connector's reaction to a verified webhook delivery. Handlers are registered by tagging them in a service provider
 * with the tag "integrations.webhook_handlers"; the signature has already been checked when handle() is called.
 *
 * handle() runs inside the database transaction that also records the delivery as processed, so its database writes commit together with that
 * status or not at all. Throwing makes the delivery retry later with backoff; throw PermanentWebhookException when retrying cannot help.
 * Side effects outside the database (HTTP calls, mail) are not rolled back, so they must be safe to repeat. Row locks the handler takes are held
 * until it returns, so keep slow work (outbound HTTP) short or outside its locked section.
 */
interface WebhookHandler
{
    public function supports(string $providerKey): bool;

    /**
     * A handler may record the public result of the delivery on it (V2 contract 7.3, 7.4): $delivery->outcome (applied, stale_ignored or
     * version_conflict), $delivery->event_version and $delivery->applied_version. They are saved with the final status; leave them unset when
     * there is no such result.
     */
    public function handle(WebhookEndpoint $endpoint, WebhookDelivery $delivery): void;
}
