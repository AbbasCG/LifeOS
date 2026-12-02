<?php

namespace App\Integrations\Webhooks;

use App\Models\WebhookEndpoint;

/**
 * Signature v2 (EMC V2 contract, section 10). The signed text names the method, the canonical path, the delivery id and the SHA-256 of the
 * body exactly as received, so a signature made for one request never verifies another (a GET, another path, another id, other bytes):
 *
 *   LIFEOS-HMAC-SHA256-V2 \n METHOD \n /api/webhooks/{publicId}[/ping | /deliveries/{eventId}] \n (empty: no query) \n TIMESTAMP \n DELIVERY \n hex(sha256(body))
 *
 *   X-LifeOS-Signature: v2=<lowercase hex HMAC-SHA256 of that text, key = the whole secret including "whsec_">
 *
 * Header values are matched exactly as received (no trimming, no case folding). The HMAC is computed whatever the timestamp, so a request
 * that is correctly signed but outside the ±300 s window can be told apart (timestamp_out_of_window) from a forged one.
 */
class SignatureV2
{
    public const PREFIX = 'LIFEOS-HMAC-SHA256-V2';

    public const TIMESTAMP = '/\A[1-9][0-9]{8,10}\z/';

    public const DELIVERY = '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,119}\z/';

    public const SIGNATURE = '/\Av2=([0-9a-f]{64})\z/';

    public static function canonical(string $method, string $path, string $timestamp, string $delivery, string $body): string
    {
        return implode("\n", [self::PREFIX, $method, $path, '', $timestamp, $delivery, hash('sha256', $body)]);
    }

    public static function sign(string $secret, string $method, string $path, string $timestamp, string $delivery, string $body): string
    {
        return 'v2='.hash_hmac('sha256', self::canonical($method, $path, $timestamp, $delivery, $body), $secret);
    }

    /**
     * Which of the endpoint's secrets signed this request: "current", "previous" (only while it has not expired or been revoked) or null.
     * Every candidate is checked without short-circuiting, so the timing does not reveal which one matched.
     */
    public function secretUsed(WebhookEndpoint $endpoint, string $canonical, ?string $signature): ?string
    {
        if ($signature === null || ! preg_match(self::SIGNATURE, $signature, $m)) {
            return null;
        }
        $candidates = ['current' => $endpoint->secret];
        if ($endpoint->previous_secret && $endpoint->previous_secret_expires_at?->isFuture()) {
            $candidates['previous'] = $endpoint->previous_secret;
        }
        $match = null;
        foreach ($candidates as $name => $secret) {
            if (hash_equals(hash_hmac('sha256', $canonical, (string) $secret), $m[1]) && $match === null) {
                $match = $name;
            }
        }

        return $match;
    }

    /** Within the window: a difference of up to tolerance_seconds (300) is accepted, one second more is not. */
    public static function withinWindow(string $timestamp): bool
    {
        return abs(now()->getTimestamp() - (int) $timestamp) <= (int) config('integrations.webhooks.tolerance_seconds', 300);
    }
}
