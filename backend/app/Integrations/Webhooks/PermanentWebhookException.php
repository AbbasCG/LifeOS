<?php

namespace App\Integrations\Webhooks;

use RuntimeException;

/**
 * Thrown by a WebhookHandler when retrying cannot help (an unknown event type, a payload that fails validation): the delivery is marked
 * failed at once instead of being tried again with backoff. Any other exception is treated as temporary.
 *
 * $errorCode is the public reason recorded with the failure (V2 contract 7.5): invalid_payload (the default), schema_unsupported,
 * unknown_priority, owner_missing, internal_error for a setup problem on the LifeOS side, or temporary_failure for an event this version
 * cannot apply yet (it stays retryable). Never put payload content in it.
 */
class PermanentWebhookException extends RuntimeException
{
    public const CODES = ['invalid_payload', 'schema_unsupported', 'unknown_priority', 'owner_missing', 'internal_error', 'temporary_failure'];

    public readonly string $errorCode;

    /** A code outside CODES is recorded as internal_error, so only documented codes ever reach the Delivery Status API. */
    public function __construct(string $message, string $errorCode = 'invalid_payload')
    {
        parent::__construct($message);
        $this->errorCode = in_array($errorCode, self::CODES, true) ? $errorCode : 'internal_error';
    }
}
