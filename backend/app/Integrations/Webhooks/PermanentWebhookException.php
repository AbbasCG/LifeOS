<?php

namespace App\Integrations\Webhooks;

use RuntimeException;

/**
 * Thrown by a WebhookHandler when retrying cannot help (an unknown event type, a payload that fails validation): the delivery is marked
 * failed at once instead of being tried again with backoff. Any other exception is treated as temporary.
 *
 * $errorCode is the public reason recorded with the failure (V2 contract 7.5): invalid_payload (the default), schema_unsupported,
 * unknown_priority, owner_missing, or internal_error for a setup problem on the LifeOS side. Never put payload content in it.
 */
class PermanentWebhookException extends RuntimeException
{
    public const CODES = ['invalid_payload', 'schema_unsupported', 'unknown_priority', 'owner_missing', 'internal_error'];

    public function __construct(string $message, public readonly string $errorCode = 'invalid_payload')
    {
        parent::__construct($message);
    }
}
