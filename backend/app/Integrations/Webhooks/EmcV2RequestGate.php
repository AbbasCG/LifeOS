<?php

namespace App\Integrations\Webhooks;

use App\Models\WebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The transport rules of an EMC V2 endpoint (V2 contract, sections 1.1 and 10), shared by the event, Ping and Delivery Status routes. Only
 * called for endpoints where WebhookEndpoint::isEmcV2() holds; every other endpoint keeps the V1 receiver unchanged.
 *
 * In this order, each answered before the signature is checked except the last two:
 *  1. X-LifeOS-Timestamp, -Delivery, -Signature or Content-Type sent twice -> 400 duplicate_header. Behind Nginx (1.23+) a repeated header
 *     reaches PHP as ONE value joined with ", ", so a comma in any of them counts as a repeat (none of their valid forms has one).
 *  2. A query string (even an empty "?") -> 400; a path that is not byte for byte the canonical one (upper-case UUID, trailing "/", "//",
 *     %XX, a proxy prefix) -> 400.
 *  3. POST body over 64 KB -> 413; GET with a body -> 400; POST without Content-Type application/json -> 400.
 *  4. X-LifeOS-Delivery not matching its pattern -> 400.
 *  5. More than 30 bad signatures a minute for this endpoint and address -> 429 with Retry-After (before any HMAC is computed).
 *  6. Signature or timestamp malformed or wrong -> 401 (one message for every cause; a V1 "sha256=" signature is never accepted).
 *  7. Correct signature, timestamp more than 300 s away -> 401 timestamp_out_of_window with the server time, so the sender can fix its clock.
 */
class EmcV2RequestGate
{
    public const MAX_BYTES = 65536;

    private const SIGNED_HEADERS = ['X-LifeOS-Timestamp', 'X-LifeOS-Delivery', 'X-LifeOS-Signature', 'Content-Type'];

    private const BAD_SIGNATURES_PER_MINUTE = 30;

    public function __construct(private SignatureV2 $signature) {}

    /**
     * @param  string  $suffix  "" for an event, "/ping", or "/deliveries/{eventId}" exactly as the route parameter holds it
     * @return array{0: ?JsonResponse, 1: ?string, 2: string} an error response (or null), the secret used ("current" or "previous"), the body
     */
    public function check(Request $request, WebhookEndpoint $endpoint, string $method, string $suffix): array
    {
        foreach (self::SIGNED_HEADERS as $header) {
            $values = $request->headers->all(strtolower($header));
            if (count($values) > 1 || str_contains((string) ($values[0] ?? ''), ',')) {
                return [self::error(400, ['error' => 'duplicate_header']), null, ''];
            }
        }
        $uri = (string) $request->server('REQUEST_URI', '');
        if (str_contains($uri, '?') || (string) $request->server('QUERY_STRING', '') !== '') {
            return [self::error(400, ['error' => 'query_not_allowed']), null, ''];
        }
        $canonical = '/api/webhooks/'.strtolower((string) $endpoint->public_id).$suffix;
        if ($uri !== $canonical) {
            return [self::error(400, ['error' => 'non_canonical_path']), null, ''];
        }

        $declared = (int) $request->header('Content-Length', '0');
        if ($method === 'POST' && $declared > self::MAX_BYTES) {
            return [self::error(413, ['error' => 'payload_too_large']), null, ''];
        }
        $body = $request->getContent();
        if ($method === 'POST' && strlen($body) > self::MAX_BYTES) {
            return [self::error(413, ['error' => 'payload_too_large']), null, ''];
        }
        if ($method === 'GET' && ($body !== '' || $declared > 0)) {
            return [self::error(400, ['error' => 'body_not_allowed']), null, ''];
        }
        if ($method === 'POST' && ! preg_match('#\Aapplication/json(\s*;\s*charset=utf-8)?\z#i', (string) $request->headers->get('Content-Type', ''))) {
            return [self::error(400, ['error' => 'content_type_not_json']), null, ''];
        }

        $delivery = $request->headers->get('X-LifeOS-Delivery');
        if (! is_string($delivery) || ! preg_match(SignatureV2::DELIVERY, $delivery)) {
            return [self::error(400, ['message' => 'A valid X-LifeOS-Delivery header is required.']), null, ''];
        }

        $limiterKey = 'wh-bad-sig:'.$endpoint->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, self::BAD_SIGNATURES_PER_MINUTE)) {
            $retry = max(1, RateLimiter::availableIn($limiterKey));

            return [self::error(429, ['message' => 'Too many invalid signatures.'])->header('Retry-After', (string) $retry), null, ''];
        }
        $timestamp = $request->headers->get('X-LifeOS-Timestamp');
        $secret = is_string($timestamp) && preg_match(SignatureV2::TIMESTAMP, $timestamp)
            ? $this->signature->secretUsed($endpoint, SignatureV2::canonical($method, $canonical, $timestamp, $delivery, $body), $request->headers->get('X-LifeOS-Signature'))
            : null;
        if ($secret === null) {
            RateLimiter::hit($limiterKey, 60);

            return [self::error(401, ['message' => 'Invalid webhook signature or timestamp.']), null, ''];
        }
        if (! SignatureV2::withinWindow((string) $timestamp)) {
            RateLimiter::hit($limiterKey, 60);

            return [self::error(401, ['error' => 'timestamp_out_of_window', 'server_time' => now()->utc()->format('Y-m-d\TH:i:s\Z')]), null, ''];
        }

        return [null, $secret, $body];
    }

    /** @param  array<string, mixed>  $body */
    public static function error(int $status, array $body): JsonResponse
    {
        return response()->json($body, $status);
    }
}
