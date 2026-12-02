<?php

namespace App\Http\Controllers;

use App\Integrations\Webhooks\DeliveryStatus;
use App\Integrations\Webhooks\EmcV2RequestGate;
use App\Integrations\Webhooks\WebhookDeliveryQueue;
use App\Integrations\Webhooks\WebhookEndpointService;
use App\Integrations\Webhooks\WebhookVerifier;
use App\Jobs\ProcessWebhookDelivery;
use App\Models\IntegrationOwnerRef;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Public receiver for signed webhooks (no session, no CSRF: authenticity comes from the HMAC). Order matters:
 * unknown or disabled endpoint -> 404 (identical, so endpoints cannot be probed), oversize -> 413, bad signature or
 * timestamp -> 401 (one message for every cause), malformed delivery id or event id -> 400, then the delivery is recorded
 * exactly once and handled by a queued job.
 *
 * Replay protection. The signature covers "<timestamp>.<raw body>" but not the X-LifeOS-Delivery header, so on its own the header
 * could be changed on a captured request to have it processed again within the timestamp window. A sender therefore puts the same
 * id in its JSON body as "event_id": when present it must equal the header (the unique delivery id is then effectively signed). An
 * endpoint with require_event_id refuses bodies without it; other endpoints keep accepting them, unchanged, for existing senders.
 */
class WebhookController extends Controller
{
    private const DELIVERY_ID = '/^[A-Za-z0-9._:\-]{1,120}$/D';

    private const EVENT_ID_MESSAGE = 'The signed body must carry an "event_id" equal to the X-LifeOS-Delivery header.';

    public function receive(Request $request, string $publicId, WebhookVerifier $verifier, WebhookDeliveryQueue $queue, EmcV2RequestGate $gate): JsonResponse
    {
        $endpoint = self::endpoint($publicId);
        if ($endpoint?->isEmcV2()) {
            return $this->receiveV2($request, $endpoint, $gate, $queue);
        }
        // Every other endpoint: the V1 receiver exactly as before (same lookup, same answers).
        $endpoint = WebhookEndpoint::where('public_id', $publicId)->where('enabled', true)->first();
        if (! $endpoint) {
            // "error" lets a V2 sender tell a gone endpoint apart (V2 contract 7.6); the V1 "message" is unchanged.
            return response()->json(['message' => 'Not found.', 'error' => 'endpoint_unavailable'], 404);
        }
        $max = (int) config('integrations.webhooks.max_bytes', 1048576);
        $declared = (int) $request->header('Content-Length', 0);
        $raw = $declared > $max ? '' : $request->getContent();
        if ($declared > $max || strlen($raw) > $max) {
            return response()->json(['message' => 'Payload too large.'], 413);
        }
        // An endpoint that requires signature v2 never accepts a V1 "sha256=" signature (V2 contract 10.4), whatever its schema version.
        if ((int) $endpoint->min_signature_version >= 2 || ! $verifier->verify($endpoint, $raw, $request->header('X-LifeOS-Signature'), $request->header('X-LifeOS-Timestamp'))) {
            return response()->json(['message' => 'Invalid webhook signature or timestamp.'], 401);
        }
        $deliveryId = trim((string) $request->header('X-LifeOS-Delivery'));
        if (! preg_match(self::DELIVERY_ID, $deliveryId)) {
            return response()->json(['message' => 'A valid X-LifeOS-Delivery header is required.'], 400);
        }
        $eventId = self::signedEventId($raw);
        if ($eventId === false || ($eventId === null && $endpoint->require_event_id) || ($eventId !== null && $eventId !== $deliveryId)) {
            return response()->json(['message' => self::EVENT_ID_MESSAGE], 400);
        }
        try {
            // In its own (savepoint) transaction so a unique-key violation never poisons an enclosing PostgreSQL transaction.
            $delivery = DB::transaction(fn () => WebhookDelivery::create([
                'webhook_endpoint_id' => $endpoint->id, 'delivery_id' => $deliveryId, 'payload_sha256' => hash('sha256', $raw),
                'size' => strlen($raw), 'payload' => $raw === '' ? null : $raw, 'status' => 'accepted', 'received_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // The sender retried an event that was already accepted: acknowledge it, do not process it twice. Only a delivery that finally
            // failed is queued again, and only when the bytes are the ones recorded (a different body under the same id is never processed).
            $existing = WebhookDelivery::where('webhook_endpoint_id', $endpoint->id)->where('delivery_id', $deliveryId)->first();
            $requeued = $existing && $queue->requeue($existing, $raw);

            return response()->json(['status' => $requeued ? 'requeued' : 'duplicate'], 202);
        }
        $endpoint->forceFill(['last_delivery_at' => now()])->save();
        ProcessWebhookDelivery::dispatch($delivery->id);

        return response()->json(['status' => 'accepted'], 202);
    }

    /**
     * An event to an EMC V2 endpoint: the transport rules (EmcV2RequestGate), then the signed event_id must equal X-LifeOS-Delivery. The
     * same event_id again: the same bytes are a duplicate (requeued only per section 3.4), other bytes are refused with 409 and change nothing.
     */
    private function receiveV2(Request $request, WebhookEndpoint $endpoint, EmcV2RequestGate $gate, WebhookDeliveryQueue $queue): JsonResponse
    {
        [$error, , $raw] = $gate->check($request, $endpoint, 'POST', '');
        if ($error) {
            return $error;
        }
        $deliveryId = (string) $request->headers->get('X-LifeOS-Delivery');
        if (self::signedEventId($raw) !== $deliveryId) {
            return response()->json(['message' => self::EVENT_ID_MESSAGE], 400);
        }
        try {
            $delivery = DB::transaction(fn () => WebhookDelivery::create([
                'webhook_endpoint_id' => $endpoint->id, 'delivery_id' => $deliveryId, 'payload_sha256' => hash('sha256', $raw),
                'size' => strlen($raw), 'payload' => $raw, 'status' => 'accepted', 'received_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            $existing = WebhookDelivery::where('webhook_endpoint_id', $endpoint->id)->where('delivery_id', $deliveryId)->first();
            if ($existing && ! hash_equals($existing->payload_sha256, hash('sha256', $raw))) {
                return response()->json(['status' => 'conflict', 'error_code' => 'event_id_reused'], 409);
            }

            return response()->json(['status' => $existing && $queue->requeue($existing, $raw) ? 'requeued' : 'duplicate'], 202);
        }
        $endpoint->forceFill(['last_delivery_at' => now()])->save();
        ProcessWebhookDelivery::dispatch($delivery->id);

        return response()->json(['status' => 'accepted'], 202);
    }

    /**
     * Signed Ping (V2 contract, section 6): proves the URL, the secret, the clock and the connection's identity. Writes nothing at all (only
     * the rate limiter's counter in the cache): no delivery row, no last_delivery_at, no job. Replaying it within the window is harmless.
     */
    public function ping(Request $request, string $publicId, EmcV2RequestGate $gate): JsonResponse
    {
        $endpoint = self::endpoint($publicId);
        if (! $endpoint?->isEmcV2()) {
            return response()->json(['error' => 'endpoint_unavailable'], 404);
        }
        [$error, $secret, $raw] = $gate->check($request, $endpoint, 'POST', '/ping');
        if ($error) {
            return $error;
        }
        if ($limited = self::perEndpointLimit('wh-ping:'.$endpoint->id, 10)) {
            return $limited;
        }
        $body = json_decode($raw, true, 4);
        $pingId = (string) $request->headers->get('X-LifeOS-Delivery');
        if (! is_array($body) || ($body['schema_version'] ?? null) !== 2 || ($body['ping_id'] ?? null) !== $pingId) {
            return response()->json(['error' => 'invalid_body'], 400);
        }
        $ownerRef = IntegrationOwnerRef::where('user_id', $endpoint->user_id)->where('provider_key', $endpoint->provider_key)
            ->where('account_key', $endpoint->account_key)->value('owner_ref');
        if (! $endpoint->user_id || ! $ownerRef) {
            // A connection without an owner or identity cannot be confirmed; created with the endpoint, so this means a broken setup.
            return response()->json(['error' => 'endpoint_unavailable'], 404);
        }

        return response()->json([
            'status' => 'ok', 'ping_id' => $pingId, 'public_id' => $endpoint->public_id, 'account_key' => $endpoint->account_key,
            'owner_ref' => $ownerRef, 'contract' => ['schema_versions' => [2], 'signature_versions' => ['v2']],
            'secret' => $secret, 'server_time' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /**
     * Signed Delivery Status (V2 contract, section 7): what happened to one event of THIS endpoint, so EMC can confirm it. Looked up by the
     * unique (endpoint, event id) pair only, so one endpoint can never see another's events. Never returns the payload, a title, a link,
     * last_error or the internal outcome. Older than the retention period, or unknown: 404 not_found (after the signature check).
     */
    public function status(Request $request, string $publicId, string $eventId, EmcV2RequestGate $gate): JsonResponse
    {
        if ($request->isMethod('HEAD')) {
            return response()->json(null, 405)->header('Allow', 'GET');
        }
        $endpoint = self::endpoint($publicId);
        if (! $endpoint?->isEmcV2()) {
            return response()->json(['error' => 'endpoint_unavailable'], 404);
        }
        [$error] = $gate->check($request, $endpoint, 'GET', '/deliveries/'.$eventId);
        if ($error) {
            return $error;
        }
        if ($limited = self::perEndpointLimit('wh-status:'.$endpoint->id, 60)) {
            return $limited;
        }
        $days = WebhookEndpointService::retentionDays($endpoint);
        $delivery = WebhookDelivery::where('webhook_endpoint_id', $endpoint->id)->where('delivery_id', $eventId)->first();
        if (! $delivery || $delivery->received_at->lt(now()->subDays($days))) {
            return response()->json(['status' => 'not_found'], 404);
        }

        return response()->json(DeliveryStatus::of($delivery, $days));
    }

    /** Any method other than the one a V2 path lists (V2 contract 1.1); HEAD on the status path is answered in status(). */
    public function methodNotAllowed(Request $request): JsonResponse
    {
        return response()->json(['message' => 'Method not allowed.'], 405)->header('Allow', (string) $request->route('allow'));
    }

    /** The per-endpoint limit of a signed Ping or status request (V2 contract 1.1, 7.7): 429 with Retry-After once used up this minute. */
    private static function perEndpointLimit(string $key, int $perMinute): ?JsonResponse
    {
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return response()->json(['message' => 'Too Many Attempts.'], 429)->header('Retry-After', (string) max(1, RateLimiter::availableIn($key)));
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    /** The enabled endpoint with this public id, whatever its letter case (only a V2 endpoint is then held to the canonical form). */
    private static function endpoint(string $publicId): ?WebhookEndpoint
    {
        return WebhookEndpoint::where('public_id', strtolower($publicId))->where('enabled', true)->first();
    }

    /**
     * The top-level "event_id" of a JSON object body: the id when it is a well-formed string, false when the key is there but malformed, null
     * when the body is not a JSON object or has no event_id (an existing sender that only uses the header).
     *
     * A body that mentions "event_id" but cannot be decoded (invalid UTF-8, nested too deep, broken JSON) is refused rather than treated as
     * having none, so a sender that relies on its event id is never silently left unprotected. A leading UTF-8 BOM is ignored.
     */
    private static function signedEventId(string $raw): string|false|null
    {
        $json = ltrim(str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw);
        if (! str_starts_with($json, '{')) {
            return null;
        }
        $body = json_decode($json, true, 64);
        if (! is_array($body)) {
            return str_contains($json, 'event_id') ? false : null;
        }
        if (! array_key_exists('event_id', $body)) {
            return null;
        }

        return is_string($body['event_id']) && preg_match(self::DELIVERY_ID, $body['event_id']) ? $body['event_id'] : false;
    }
}
