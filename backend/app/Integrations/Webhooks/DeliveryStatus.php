<?php

namespace App\Integrations\Webhooks;

use App\Models\WebhookDelivery;

/**
 * The public view of one delivery for the Delivery Status API (V2 contract, sections 7.2 to 7.5). Only these fields, never the payload, a
 * title, a link, last_error or the internal outcome:
 *
 *  - status: queued | retrying | processed | ignored | failed (the internal "accepted" is reported as "queued").
 *  - result (processed only): applied | stale_ignored | version_conflict; null for a row processed before results were recorded.
 *  - applied_version: the version LifeOS holds after an applied or stale_ignored event (a confirmation); null otherwise, version_conflict
 *    included (it is not a confirmation).
 *  - error_code (failed only): the recorded code, or internal_error for a row that failed before codes were recorded.
 */
class DeliveryStatus
{
    public const RESULTS = ['applied', 'stale_ignored', 'version_conflict'];

    /** @return array<string, mixed> */
    public static function of(WebhookDelivery $delivery, int $retentionDays): array
    {
        $status = match ($delivery->status) {
            'accepted' => 'queued',
            'retrying', 'processed', 'ignored', 'failed' => $delivery->status,
            default => 'queued',
        };
        $result = $status === 'processed' && in_array($delivery->outcome, self::RESULTS, true) ? $delivery->outcome : null;

        return [
            'event_id' => $delivery->delivery_id,
            'status' => $status,
            'result' => $result,
            'event_version' => $delivery->event_version,
            'applied_version' => in_array($result, ['applied', 'stale_ignored'], true) ? $delivery->applied_version : null,
            'error_code' => $status === 'failed' ? ($delivery->error_code ?? 'internal_error') : null,
            'attempts' => (int) $delivery->attempts,
            'received_at' => $delivery->received_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'processed_at' => $delivery->processed_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'retained_until' => $delivery->received_at?->addDays($retentionDays)->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
