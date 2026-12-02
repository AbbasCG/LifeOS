<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Identity\OwnerRefs;
use App\Integrations\Webhooks\DeliveryStatus;
use App\Integrations\Webhooks\EmcV2RequestGate;
use App\Integrations\Webhooks\SignatureV2;
use App\Integrations\Webhooks\WebhookEndpointService;
use App\Integrations\Webhooks\WebhookVerifier;
use App\Models\IntegrationOwnerRef;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * EMC × LifeOS V2, PR-3: the V2 transport (contract sections 1.1, 3.2, 3.4, 6, 7, 10) against the shared vectors file
 * (tests/Fixtures/emc/signature-vectors.json, the same bytes EMC tests against) and the transport rule cases RC1-RC17 and RC23.
 *
 * The clock is the vectors' timestamp (2026-11-26T12:00:00Z). ticket.sync itself is applied by PR-4: until then a schema_version 2 event on a
 * V2 endpoint is accepted (202) and fails as temporary_failure, keeping its payload for a later run (a V1 body fails as schema_unsupported).
 * RC18-RC22 and RC24 belong to PR-4.
 */
class EmcV2TransportTest extends TestCase
{
    use RefreshDatabase;

    private array $file;

    private User $user;

    private WebhookEndpoint $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = json_decode((string) file_get_contents(base_path('tests/Fixtures/emc/signature-vectors.json')), true);
        $this->travelTo(CarbonImmutable::createFromTimestampUTC((int) $this->file['inputs']['timestamp']));
        $this->user = User::factory()->create();
        $this->endpoint = $this->emcV2Endpoint($this->user, 'default', $this->file['inputs']['public_id'], $this->file['inputs']['secret']);
    }

    private function emcV2Endpoint(User $user, string $account, string $publicId, string $secret): WebhookEndpoint
    {
        $endpoint = app(WebhookEndpointService::class)->create('emc', $user, 'EMC', requireEventId: true, accountKey: $account)['endpoint'];
        $endpoint->forceFill(['public_id' => $publicId, 'secret' => $secret, 'min_signature_version' => 2, 'min_schema_version' => 2])->save();
        app(OwnerRefs::class)->ensure($user, 'emc', $account);

        return $endpoint->fresh();
    }

    /** @return array<string, mixed> */
    private function vector(int $id): array
    {
        return collect($this->file['vectors'])->firstWhere('id', $id);
    }

    /**
     * Send a request exactly as given (no re-encoding). $headers override or extend the vector's signed headers.
     *
     * @param  array<string, string|null>  $headers
     */
    private function send(string $method, string $uri, string $body, array $headers): TestResponse
    {
        $server = [];
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    /** A vector as EMC sends it: its method, path, body and presented signature. */
    private function sendVector(int $id, array $override = [], ?string $uri = null, ?string $body = null): TestResponse
    {
        $v = $this->vector($id);

        return $this->send($v['method'], $uri ?? $v['path'], $body ?? $v['body'], array_merge(array_filter([
            'Content-Type' => $v['method'] === 'POST' ? 'application/json' : null,
            'X-LifeOS-Timestamp' => (string) $v['timestamp'], 'X-LifeOS-Delivery' => $v['delivery'], 'X-LifeOS-Signature' => $v['presented_signature'],
        ]), $override));
    }

    /** A correctly signed V2 request for any method, path, delivery id and body (the clock's timestamp unless given). */
    private function signed(string $method, string $path, string $delivery, string $body, array $override = [], ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $ts = (string) ($timestamp ?? now()->getTimestamp());
        $canonicalPath = strtolower(explode('?', $path, 2)[0]);   // not parse_url: it reads "ops:1042" as a port

        return $this->send($method, $path, $body, array_merge(array_filter([
            'Content-Type' => $method === 'POST' ? 'application/json' : null, 'X-LifeOS-Timestamp' => $ts, 'X-LifeOS-Delivery' => $delivery,
            'X-LifeOS-Signature' => SignatureV2::sign($secret ?? $this->file['inputs']['secret'], $method === 'HEAD' ? 'GET' : $method, $canonicalPath, $ts, $delivery, $body),
        ]), $override));
    }

    private function base(): string
    {
        return '/api/webhooks/'.$this->file['inputs']['public_id'];
    }

    /** Rows in every table: the Ping must change none of them. */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    // ---- the vectors file ----------------------------------------------------------------------------------------------------------

    public function test_every_vector_matches_the_canonical_text_body_hash_and_signature_this_code_computes(): void
    {
        $this->assertSame('emc-v2-final', $this->file['version']);
        $this->assertCount(10, $this->file['vectors']);
        foreach ($this->file['vectors'] as $v) {
            $this->assertSame($v['body_bytes'], strlen($v['body']), "vector {$v['id']} length");
            $this->assertSame($v['body_sha256'], hash('sha256', $v['body']), "vector {$v['id']} body hash");
            if ($v['scheme'] === 'v1') {
                $this->assertSame($v['correct_signature'], WebhookVerifier::sign($v['secret'], (int) $v['timestamp'], $v['body']), "vector {$v['id']} (V1)");

                continue;
            }
            $this->assertSame($v['canonical'], SignatureV2::canonical($v['method'], $v['path'], (string) $v['timestamp'], $v['delivery'], $v['body']), "vector {$v['id']} canonical");
            $this->assertSame($v['correct_signature'], SignatureV2::sign($v['secret'], $v['method'], $v['path'], (string) $v['timestamp'], $v['delivery'], $v['body']), "vector {$v['id']} signature");
        }
    }

    public function test_vector_1_and_vector_8_are_accepted_and_vector_10_too(): void
    {
        foreach ([1, 8, 10] as $id) {
            $this->sendVector($id)->assertStatus(202)->assertExactJson(['status' => 'accepted']);
        }
        $this->assertSame(3, WebhookDelivery::where('webhook_endpoint_id', $this->endpoint->id)->count());
    }

    public function test_vector_4_and_vector_5_signatures_of_another_request_are_refused(): void
    {
        $this->sendVector(4)->assertStatus(401);   // the POST's signature presented on a GET
        $this->sendVector(5)->assertStatus(401);   // vector 1's signature on a body with one more space
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_vector_6_v1_signature_is_refused_by_an_emc_v2_endpoint_and_still_accepted_by_a_generic_one(): void
    {
        $this->sendVector(6)->assertStatus(401);

        $generic = app(WebhookEndpointService::class)->create('n8n', $this->user, 'n8n')['endpoint'];
        $generic->forceFill(['secret' => $this->file['inputs']['secret']])->save();
        $this->sendVector(6, uri: '/api/webhooks/'.$generic->public_id)->assertStatus(202)->assertExactJson(['status' => 'accepted']);
    }

    public function test_vector_7_a_v1_body_signed_v2_is_accepted_then_fails_with_schema_unsupported(): void
    {
        $this->sendVector(7)->assertStatus(202);

        $delivery = WebhookDelivery::where('delivery_id', 'evt_01JDV1LEGACY01')->sole();
        $this->assertSame(['failed', 'schema_unsupported'], [$delivery->status, $delivery->error_code]);
    }

    // ---- Ping -----------------------------------------------------------------------------------------------------------------------

    public function test_vector_2_ping_confirms_the_connection_with_owner_ref_and_writes_nothing(): void
    {
        $before = $this->rowCounts();
        $lastDelivery = $this->endpoint->last_delivery_at;
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            // Only the rate limiter's counter may be written (the cache table when the cache store is the database).
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) && ! preg_match('/\b(cache|cache_locks)\b/', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $response = $this->sendVector(2)->assertOk();
        $this->assertSame([], $writes, 'the Ping wrote to the database');

        $ownerRef = IntegrationOwnerRef::where('user_id', $this->user->id)->value('owner_ref');
        $response->assertExactJson([
            'status' => 'ok', 'ping_id' => 'ping_01JDV2PING0001', 'public_id' => $this->file['inputs']['public_id'], 'account_key' => 'default',
            'owner_ref' => $ownerRef, 'contract' => ['schema_versions' => [2], 'signature_versions' => ['v2']], 'secret' => 'current',
            'server_time' => '2026-11-26T12:00:00Z',
        ]);
        $this->assertMatchesRegularExpression(OwnerRefs::PATTERN, $ownerRef);
        $this->assertSame($before, $this->rowCounts(), 'no row in any table changed');
        $this->assertEquals($lastDelivery, $this->endpoint->fresh()->last_delivery_at);
        $this->assertLessThan(2048, strlen((string) $response->getContent()));

        $this->sendVector(2)->assertOk();   // the same Ping again inside the window is accepted (nothing is stored)
    }

    public function test_vector_9_ping_with_the_previous_secret_says_previous_until_it_expires_or_is_revoked(): void
    {
        $this->endpoint->forceFill(['previous_secret' => $this->file['inputs']['previous_secret'], 'previous_secret_expires_at' => now()->addHours(24)])->save();
        $this->sendVector(9)->assertOk()->assertJsonPath('secret', 'previous');
        $this->sendVector(2)->assertOk()->assertJsonPath('secret', 'current');

        $this->artisan('lifeos:webhooks:rotate-secret '.$this->endpoint->public_id.' --revoke-previous')->assertSuccessful();
        $this->sendVector(9)->assertStatus(401);

        $this->endpoint->forceFill(['previous_secret' => $this->file['inputs']['previous_secret'], 'previous_secret_expires_at' => now()->subSecond()])->save();
        $this->sendVector(9)->assertStatus(401);
    }

    public function test_rc23_owner_ref_survives_rotation_and_a_recreated_endpoint_and_differs_per_user_and_account(): void
    {
        $first = $this->sendVector(2)->assertOk()->json('owner_ref');

        $this->artisan('lifeos:webhooks:rotate-secret '.$this->endpoint->public_id)->expectsOutputToContain('Secret: whsec_')->assertSuccessful();
        $secret = $this->endpoint->fresh()->secret;
        $this->assertSame($first, $this->signed('POST', $this->base().'/ping', 'ping_after_rotation', '{"schema_version":2,"ping_id":"ping_after_rotation"}', secret: $secret)->assertOk()->json('owner_ref'));

        $this->endpoint->delete();
        $recreated = $this->emcV2Endpoint($this->user, 'default', '0b1c2d3e-4f50-4a61-8b72-9c83d4e5f607', 'whsec_test_only_recreated');
        $this->assertSame($first, $this->signed('POST', '/api/webhooks/'.$recreated->public_id.'/ping', 'ping_recreated', '{"schema_version":2,"ping_id":"ping_recreated"}', secret: 'whsec_test_only_recreated')->assertOk()->json('owner_ref'));

        $other = $this->emcV2Endpoint(User::factory()->create(), 'default', '1c2d3e4f-5061-4b72-9c83-d4e5f6071829', 'whsec_test_only_other');
        $hr = $this->emcV2Endpoint($this->user, 'hr', '2d3e4f50-6172-4c83-9d94-e5f60718293a', 'whsec_test_only_hr');
        $refs = [
            $this->signed('POST', '/api/webhooks/'.$other->public_id.'/ping', 'p1', '{"schema_version":2,"ping_id":"p1"}', secret: 'whsec_test_only_other')->json('owner_ref'),
            $this->signed('POST', '/api/webhooks/'.$hr->public_id.'/ping', 'p2', '{"schema_version":2,"ping_id":"p2"}', secret: 'whsec_test_only_hr')->json('owner_ref'),
        ];
        $this->assertCount(3, array_unique([$first, ...$refs]));
    }

    public function test_a_ping_with_a_wrong_body_or_to_an_endpoint_that_is_not_emc_v2_is_refused(): void
    {
        $this->signed('POST', $this->base().'/ping', 'ping_1', '{"schema_version":2,"ping_id":"other"}')->assertStatus(400)->assertExactJson(['error' => 'invalid_body']);
        $this->signed('POST', $this->base().'/ping', 'ping_1', '{"schema_version":1,"ping_id":"ping_1"}')->assertStatus(400);
        $this->signed('POST', $this->base().'/ping', 'ping_1', 'not json')->assertStatus(400);

        $generic = app(WebhookEndpointService::class)->create('n8n', $this->user, 'n8n')['endpoint'];
        $this->signed('POST', '/api/webhooks/'.$generic->public_id.'/ping', 'ping_1', '{"schema_version":2,"ping_id":"ping_1"}')->assertStatus(404)->assertExactJson(['error' => 'endpoint_unavailable']);
        $this->signed('POST', '/api/webhooks/5e6f7081-92a3-4b4c-8d5e-6f708192a3b4/ping', 'ping_1', '{"schema_version":2,"ping_id":"ping_1"}')->assertStatus(404)->assertExactJson(['error' => 'endpoint_unavailable']);
        $this->endpoint->forceFill(['enabled' => false])->save();
        $this->sendVector(2)->assertStatus(404)->assertExactJson(['error' => 'endpoint_unavailable']);
    }

    public function test_an_emc_endpoint_still_on_v1_has_no_ping_or_status(): void
    {
        $v1 = app(WebhookEndpointService::class)->create('emc', $this->user, 'EMC v1', requireEventId: true, accountKey: 'v1')['endpoint'];

        $this->signed('POST', '/api/webhooks/'.$v1->public_id.'/ping', 'ping_1', '{"schema_version":2,"ping_id":"ping_1"}')->assertStatus(404)->assertExactJson(['error' => 'endpoint_unavailable']);
        $this->signed('GET', '/api/webhooks/'.$v1->public_id.'/deliveries/evt_1', 'req_1', '')->assertStatus(404)->assertExactJson(['error' => 'endpoint_unavailable']);
    }

    public function test_an_endpoint_that_requires_signature_v2_refuses_a_v1_signature_whatever_its_schema(): void
    {
        ['endpoint' => $generic, 'secret' => $secret] = app(WebhookEndpointService::class)->create('n8n', $this->user, 'n8n');
        $body = '{"event_id":"e1"}';
        $ts = now()->getTimestamp();
        $send = fn () => $this->send('POST', '/api/webhooks/'.$generic->public_id, $body, ['Content-Type' => 'application/json', 'X-LifeOS-Timestamp' => (string) $ts, 'X-LifeOS-Delivery' => 'e1', 'X-LifeOS-Signature' => WebhookVerifier::sign($secret, $ts, $body)]);

        $generic->forceFill(['min_signature_version' => 2])->save();
        $send()->assertStatus(401);
        $generic->forceFill(['min_signature_version' => 1])->save();
        $send()->assertStatus(202);
    }

    // ---- clock, paths, methods, headers (RC1-RC12, RC16, RC17) ----------------------------------------------------------------------

    public function test_rc1_rc2_a_timestamp_300_seconds_away_is_accepted_and_301_is_refused_with_the_server_time(): void
    {
        foreach ([300, -300] as $offset) {
            $this->travelTo(CarbonImmutable::createFromTimestampUTC(1795694400 + $offset));
            $this->sendVector(2)->assertOk();
        }
        foreach ([301, -301] as $offset) {
            $this->travelTo(CarbonImmutable::createFromTimestampUTC(1795694400 + $offset));
            $this->sendVector(2)->assertStatus(401)->assertExactJson(['error' => 'timestamp_out_of_window', 'server_time' => now()->utc()->format('Y-m-d\TH:i:s\Z')]);
        }
    }

    public function test_rc3_rc4_rc5_a_path_that_is_not_canonical_is_refused_before_the_signature(): void
    {
        $this->sendVector(3, uri: '/api/webhooks/'.strtoupper($this->file['inputs']['public_id']).'/deliveries/evt_01JDV2SYNC0001')->assertStatus(400)->assertExactJson(['error' => 'non_canonical_path']);
        $encoded = $this->base().'/deliveries/ops%3A1042';   // "ops:1042" percent-encoded, even though correctly signed for its decoded path
        $this->signed('GET', $encoded, 'req_encoded', '', ['X-LifeOS-Signature' => SignatureV2::sign($this->file['inputs']['secret'], 'GET', $this->base().'/deliveries/ops:1042', (string) now()->getTimestamp(), 'req_encoded', '')])
            ->assertStatus(400)->assertExactJson(['error' => 'non_canonical_path']);
        $this->signed('GET', $this->base().'/deliveries/ops:1042', 'req_plain', '')->assertStatus(404)->assertExactJson(['status' => 'not_found']);
        $this->sendVector(3)->assertStatus(404)->assertExactJson(['status' => 'not_found']);   // the canonical form passes
    }

    public function test_the_gate_compares_the_raw_request_uri_a_server_passes_including_a_trailing_slash_double_slash_and_bare_question_mark(): void
    {
        // The test client trims a trailing "/" and drops a bare "?", so the gate gets the REQUEST_URI a web server would pass (the Nginx +
        // PHP-FPM CI job sends the same requests for real).
        $v = $this->vector(3);
        $check = function (string $rawUri) use ($v): array {
            $request = Request::create($v['path'], 'GET', server: ['HTTP_X_LIFEOS_TIMESTAMP' => (string) $v['timestamp'], 'HTTP_X_LIFEOS_DELIVERY' => $v['delivery'], 'HTTP_X_LIFEOS_SIGNATURE' => $v['presented_signature']]);
            $request->server->set('REQUEST_URI', $rawUri);
            [$error] = app(EmcV2RequestGate::class)->check($request, $this->endpoint, 'GET', '/deliveries/evt_01JDV2SYNC0001');

            return $error ? [$error->getStatusCode(), $error->getData(true)] : [200, null];
        };

        $this->assertSame([200, null], $check($v['path']));
        $this->assertSame([400, ['error' => 'non_canonical_path']], $check($v['path'].'/'));
        $this->assertSame([400, ['error' => 'non_canonical_path']], $check(str_replace('/deliveries/', '//deliveries/', $v['path'])));
        $this->assertSame([400, ['error' => 'non_canonical_path']], $check('/proxy'.$v['path']));
        $this->assertSame([400, ['error' => 'query_not_allowed']], $check($v['path'].'?'));
    }

    public function test_rc6_head_is_refused_on_all_three_paths_and_other_methods_on_the_v2_paths(): void
    {
        foreach ([$this->base(), $this->base().'/ping', $this->base().'/deliveries/evt_01JDV2SYNC0001'] as $path) {
            $this->signed('HEAD', $path, 'req_head', '')->assertStatus(405);
        }
        $this->call('OPTIONS', $this->base().'/ping')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->call('OPTIONS', $this->base().'/deliveries/evt_1')->assertStatus(405)->assertHeader('Allow', 'GET');
        $this->call('PUT', $this->base().'/ping')->assertStatus(405);
        $this->call('DELETE', $this->base().'/deliveries/evt_1')->assertStatus(405);
    }

    public function test_rc7_rc8_a_get_with_a_body_and_any_query_string_are_refused(): void
    {
        $this->signed('GET', $this->base().'/deliveries/evt_01JDV2SYNC0001', 'req_1', '{}')->assertStatus(400)->assertExactJson(['error' => 'body_not_allowed']);
        $this->sendVector(1, uri: $this->base().'?x=1')->assertStatus(400)->assertExactJson(['error' => 'query_not_allowed']);
        // A bare "?" is lost by the test client; the Nginx + PHP-FPM CI job sends it for real.
        $this->sendVector(2, uri: $this->base().'/ping?a')->assertStatus(400)->assertExactJson(['error' => 'query_not_allowed']);
        $this->sendVector(3, uri: $this->base().'/deliveries/evt_01JDV2SYNC0001?a')->assertStatus(400);
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_rc9_rc10_rc12_v1_signatures_and_upper_case_hex_are_refused(): void
    {
        $ts = (string) now()->getTimestamp();
        $v1 = fn (string $body) => WebhookVerifier::sign($this->file['inputs']['secret'], (int) $ts, $body);
        $ping = '{"schema_version":2,"ping_id":"ping_v1"}';
        $this->send('POST', $this->base().'/ping', $ping, ['Content-Type' => 'application/json', 'X-LifeOS-Timestamp' => $ts, 'X-LifeOS-Delivery' => 'ping_v1', 'X-LifeOS-Signature' => $v1($ping)])->assertStatus(401);
        $this->send('GET', $this->base().'/deliveries/evt_x', '', ['X-LifeOS-Timestamp' => $ts, 'X-LifeOS-Delivery' => 'req_v1', 'X-LifeOS-Signature' => $v1('')])->assertStatus(401);
        $body = $this->vector(1)['body'];
        $this->send('POST', $this->base(), $body, ['Content-Type' => 'application/json', 'X-LifeOS-Timestamp' => $ts, 'X-LifeOS-Delivery' => 'evt_01JDV2SYNC0001', 'X-LifeOS-Signature' => $v1($body)])->assertStatus(401);
        $this->sendVector(1, ['X-LifeOS-Signature' => 'v2='.strtoupper(substr($this->vector(1)['correct_signature'], 3))])->assertStatus(401);
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_rc11_rc17_a_repeated_header_is_refused_and_two_schemes_in_one_value_do_not_verify(): void
    {
        // Behind Nginx a repeated header arrives as one value joined with ", " (the Nginx + PHP-FPM CI job sends real duplicates).
        $sig = $this->vector(1)['correct_signature'];
        foreach ([
            ['X-LifeOS-Signature' => $sig.', '.$sig], ['X-LifeOS-Timestamp' => '1795694400, 1795694400'],
            ['X-LifeOS-Delivery' => 'evt_01JDV2SYNC0001, evt_01JDV2SYNC0001'], ['Content-Type' => 'application/json, application/json'],
        ] as $override) {
            $this->sendVector(1, $override)->assertStatus(400)->assertExactJson(['error' => 'duplicate_header']);
        }
        $this->sendVector(1, ['X-LifeOS-Signature' => 'sha256='.str_repeat('a', 64).' '.$sig])->assertStatus(401);
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function test_rc16_an_emc_v2_body_over_64_kb_is_refused_and_one_of_exactly_64_kb_is_not(): void
    {
        $head = '{"schema_version":2,"event_id":"evt_big","pad":"';
        $event = fn (int $size) => $head.str_repeat('x', $size - strlen($head) - 2).'"}';
        $this->assertSame(65537, strlen($event(65537)));
        $this->signed('POST', $this->base(), 'evt_big', $event(65537))->assertStatus(413);
        $this->signed('POST', $this->base(), 'evt_big', $event(65536))->assertStatus(202);
    }

    public function test_a_post_without_json_content_type_or_with_a_malformed_delivery_id_is_refused(): void
    {
        $this->sendVector(1, ['Content-Type' => 'text/plain'])->assertStatus(400)->assertExactJson(['error' => 'content_type_not_json']);
        $this->sendVector(1, ['X-LifeOS-Delivery' => '-starts-with-a-dash'])->assertStatus(400);
        $this->sendVector(1, ['X-LifeOS-Delivery' => str_repeat('a', 121)])->assertStatus(400);
    }

    // ---- events: event_id (RC13-RC15) and redelivery -------------------------------------------------------------------------------

    public function test_rc13_the_signed_event_id_must_equal_the_delivery_header(): void
    {
        $body = str_replace('evt_01JDV2SYNC0001', 'evt_other', $this->vector(1)['body']);
        $this->signed('POST', $this->base(), 'evt_01JDV2SYNC0001', $body)->assertStatus(400);
        $this->signed('POST', $this->base(), 'evt_none', '{"schema_version":2,"type":"ticket.sync"}')->assertStatus(400);
    }

    public function test_rc14_rc15_the_same_bytes_again_are_a_duplicate_and_other_bytes_under_the_same_event_id_are_a_conflict(): void
    {
        $this->sendVector(1)->assertStatus(202)->assertExactJson(['status' => 'accepted']);
        // As it will be once ticket.sync is applied (PR-4): processed. A processed delivery is never run again.
        WebhookDelivery::sole()->forceFill(['status' => 'processed', 'error_code' => null, 'outcome' => 'applied', 'payload' => null])->save();
        $row = WebhookDelivery::sole()->only(['payload_sha256', 'status', 'error_code', 'attempts']);

        $this->travel(5)->seconds();
        $this->signed('POST', $this->base(), 'evt_01JDV2SYNC0001', $this->vector(1)['body'])->assertStatus(202)->assertExactJson(['status' => 'duplicate']);
        $other = str_replace('"version":7', '"version":9', $this->vector(1)['body']);
        $this->signed('POST', $this->base(), 'evt_01JDV2SYNC0001', $other)->assertStatus(409)->assertExactJson(['status' => 'conflict', 'error_code' => 'event_id_reused']);

        $this->assertSame($row, WebhookDelivery::sole()->only(['payload_sha256', 'status', 'error_code', 'attempts']), 'the recorded delivery is unchanged');
    }

    public function test_redelivering_a_permanent_failure_is_a_duplicate_and_a_temporary_one_is_requeued(): void
    {
        $this->sendVector(7)->assertStatus(202);   // fails with schema_unsupported (permanent)
        $this->signed('POST', $this->base(), 'evt_01JDV1LEGACY01', $this->vector(7)['body'])->assertStatus(202)->assertExactJson(['status' => 'duplicate']);

        WebhookDelivery::sole()->forceFill(['error_code' => 'temporary_failure', 'payload' => $this->vector(7)['body']])->save();
        $this->signed('POST', $this->base(), 'evt_01JDV1LEGACY01', $this->vector(7)['body'])->assertStatus(202)->assertExactJson(['status' => 'requeued']);

        // Once the retention emptied a failed payload it is not run again, even from the same bytes (payload_expired).
        WebhookDelivery::sole()->forceFill(['status' => 'failed', 'error_code' => 'temporary_failure', 'payload' => null])->save();
        $this->signed('POST', $this->base(), 'evt_01JDV1LEGACY01', $this->vector(7)['body'])->assertStatus(202)->assertExactJson(['status' => 'duplicate']);
        $this->assertNull(WebhookDelivery::sole()->payload);
    }

    // ---- Delivery Status API ----------------------------------------------------------------------------------------------------------

    public function test_vector_3_reports_a_delivery_of_this_endpoint_with_only_the_public_fields(): void
    {
        $this->sendVector(1)->assertStatus(202);

        $response = $this->sendVector(3)->assertOk();

        $response->assertExactJson([
            'event_id' => 'evt_01JDV2SYNC0001', 'status' => 'failed', 'result' => null, 'event_version' => null, 'applied_version' => null,
            'error_code' => 'temporary_failure', 'attempts' => 1, 'received_at' => '2026-11-26T12:00:00Z', 'processed_at' => '2026-11-26T12:00:00Z',
            'retained_until' => '2026-12-26T12:00:00Z',
        ]);
        foreach (['Replace the meeting-room display', 'edumc.nl', 'payload', 'last_error', 'outcome', 'assignment'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }
    }

    public function test_status_maps_every_state_and_only_confirms_applied_or_stale_ignored(): void
    {
        $make = fn (string $id, array $attrs) => WebhookDelivery::create(array_merge([
            'webhook_endpoint_id' => $this->endpoint->id, 'delivery_id' => $id, 'payload_sha256' => str_repeat('c', 64), 'size' => 2, 'received_at' => now(),
        ], $attrs));
        $make('e_queued', ['status' => 'accepted']);
        $make('e_retrying', ['status' => 'retrying', 'attempts' => 2]);
        $make('e_applied', ['status' => 'processed', 'outcome' => 'applied', 'event_version' => 7, 'applied_version' => 7]);
        $make('e_stale', ['status' => 'processed', 'outcome' => 'stale_ignored', 'event_version' => 5, 'applied_version' => 9]);
        $make('e_conflict', ['status' => 'processed', 'outcome' => 'version_conflict', 'event_version' => 9, 'applied_version' => 9]);
        $make('e_legacy_ok', ['status' => 'processed']);
        $make('e_ignored', ['status' => 'ignored']);
        $make('e_failed_old', ['status' => 'failed']);

        $get = fn (string $id) => $this->signed('GET', $this->base().'/deliveries/'.$id, 'req_'.$id, '')->assertOk()->json();
        $pick = fn (array $j) => [$j['status'], $j['result'], $j['applied_version'], $j['error_code']];
        $this->assertSame(['queued', null, null, null], $pick($get('e_queued')));
        $this->assertSame(['retrying', null, null, null], $pick($get('e_retrying')));
        $this->assertSame(['processed', 'applied', 7, null], $pick($get('e_applied')));
        $this->assertSame(['processed', 'stale_ignored', 9, null], $pick($get('e_stale')));
        $this->assertSame(['processed', 'version_conflict', null, null], $pick($get('e_conflict')), 'a conflict is never a confirmation');
        $this->assertSame(['processed', null, null, null], $pick($get('e_legacy_ok')));
        $this->assertSame(['ignored', null, null, null], $pick($get('e_ignored')));
        $this->assertSame(['failed', null, null, 'internal_error'], $pick($get('e_failed_old')), 'an old failed row without a code');
    }

    public function test_status_is_isolated_per_endpoint_and_ends_with_the_retention_period(): void
    {
        $other = $this->emcV2Endpoint(User::factory()->create(), 'default', '3e4f5061-7283-4d94-8ea5-f60718293a4b', 'whsec_test_only_other');
        WebhookDelivery::create(['webhook_endpoint_id' => $other->id, 'delivery_id' => 'evt_of_other', 'payload_sha256' => str_repeat('d', 64), 'size' => 2, 'status' => 'processed', 'received_at' => now()]);
        WebhookDelivery::create(['webhook_endpoint_id' => $this->endpoint->id, 'delivery_id' => 'evt_old', 'payload_sha256' => str_repeat('d', 64), 'size' => 2, 'status' => 'processed', 'received_at' => now()->subDays(31)]);

        $this->signed('GET', $this->base().'/deliveries/evt_of_other', 'req_1', '')->assertStatus(404)->assertExactJson(['status' => 'not_found']);
        $this->signed('GET', $this->base().'/deliveries/evt_old', 'req_2', '')->assertStatus(404)->assertExactJson(['status' => 'not_found']);
        WebhookDelivery::create(['webhook_endpoint_id' => $this->endpoint->id, 'delivery_id' => 'evt_30_days', 'payload_sha256' => str_repeat('d', 64), 'size' => 2, 'status' => 'processed', 'received_at' => now()->subDays(30)]);
        $this->signed('GET', $this->base().'/deliveries/evt_30_days', 'req_4', '')->assertOk()->assertJsonPath('retained_until', '2026-11-26T12:00:00Z');
        $this->signed('GET', '/api/webhooks/3e4f5061-7283-4d94-8ea5-f60718293a4b/deliveries/evt_of_other', 'req_3', '')->assertStatus(401);
    }

    public function test_the_retained_until_date_follows_the_endpoint_retention(): void
    {
        $delivery = WebhookDelivery::create(['webhook_endpoint_id' => $this->endpoint->id, 'delivery_id' => 'e1', 'payload_sha256' => str_repeat('e', 64), 'size' => 2, 'status' => 'processed', 'received_at' => now()]);

        $this->assertSame('2026-12-26T12:00:00Z', DeliveryStatus::of($delivery, WebhookEndpointService::retentionDays($this->endpoint))['retained_until']);
    }

    // ---- rate limits ------------------------------------------------------------------------------------------------------------------

    public function test_bad_signatures_are_limited_to_thirty_a_minute_with_retry_after(): void
    {
        foreach (range(1, 30) as $i) {
            $this->sendVector(5)->assertStatus(401);
        }
        $response = $this->sendVector(1)->assertStatus(429);   // even a correct one, until the minute is over
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));

        $this->travel(61)->seconds();
        $this->signed('POST', $this->base(), 'evt_01JDV2SYNC0001', $this->vector(1)['body'])->assertStatus(202);
    }

    public function test_unsigned_requests_to_a_known_public_id_do_not_use_up_the_senders_ping_and_status_budget(): void
    {
        foreach (range(1, 25) as $i) {
            $this->send('POST', $this->base().'/ping', '{}', ['Content-Type' => 'application/json', 'X-LifeOS-Timestamp' => '1795694400', 'X-LifeOS-Delivery' => 'p'.$i, 'X-LifeOS-Signature' => 'v2='.str_repeat('0', 64)])->assertStatus(401);
        }
        $this->travel(61)->seconds();   // the bad-signature limit (30 a minute per address) is not the sender's either
        $this->signed('POST', $this->base().'/ping', 'ping_real', '{"schema_version":2,"ping_id":"ping_real"}')->assertOk();
        $this->signed('GET', $this->base().'/deliveries/evt_x', 'req_real', '')->assertStatus(404)->assertExactJson(['status' => 'not_found']);
    }

    public function test_a_schema_version_2_event_before_pr4_keeps_its_payload_and_is_requeued_by_a_redelivery(): void
    {
        $this->sendVector(1)->assertStatus(202);
        $delivery = WebhookDelivery::sole();
        $this->assertSame(['failed', 'temporary_failure', true], [$delivery->status, $delivery->error_code, $delivery->payload !== null]);

        $this->signed('POST', $this->base(), 'evt_01JDV2SYNC0001', $this->vector(1)['body'])->assertStatus(202)->assertExactJson(['status' => 'requeued']);
    }

    public function test_ping_is_limited_to_ten_and_status_to_sixty_a_minute_per_endpoint_with_retry_after(): void
    {
        foreach (range(1, 10) as $i) {
            $this->sendVector(2)->assertOk();
        }
        $this->assertGreaterThan(0, (int) $this->sendVector(2)->assertStatus(429)->headers->get('Retry-After'));

        foreach (range(1, 60) as $i) {
            $this->sendVector(3)->assertStatus(404);
        }
        $this->assertGreaterThan(0, (int) $this->sendVector(3)->assertStatus(429)->headers->get('Retry-After'));
    }

    // ---- outcomes and error codes -------------------------------------------------------------------------------------------------

    public function test_an_emc_endpoint_created_by_the_command_is_on_the_v2_contract(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);
        $this->artisan('lifeos:emc:create-endpoint owner@example.com --account=ops')->assertSuccessful();

        $created = WebhookEndpoint::where('account_key', 'ops')->sole();
        $this->assertSame([2, 2, true], [$created->min_signature_version, $created->min_schema_version, $created->isEmcV2()]);
    }

    public function test_the_migration_gives_an_existing_emc_endpoint_without_one_an_owner_ref(): void
    {
        $legacy = app(WebhookEndpointService::class)->create('emc', $this->user, 'EMC old', requireEventId: true, accountKey: 'legacy')['endpoint'];
        $this->assertNull(IntegrationOwnerRef::where('account_key', 'legacy')->first());

        (require base_path('database/migrations/2026_12_02_100002_create_owner_refs_for_existing_emc_endpoints.php'))->up();
        (require base_path('database/migrations/2026_12_02_100002_create_owner_refs_for_existing_emc_endpoints.php'))->up();

        $this->assertSame(1, IntegrationOwnerRef::where('user_id', $legacy->user_id)->where('account_key', 'legacy')->count());
    }

    public function test_the_rotate_command_prints_the_new_secret_once_and_keeps_the_previous_for_the_overlap(): void
    {
        $old = $this->endpoint->secret;
        $this->artisan('lifeos:webhooks:rotate-secret '.strtoupper($this->endpoint->public_id))->expectsOutputToContain('Secret: whsec_')->assertSuccessful();

        $fresh = $this->endpoint->fresh();
        $this->assertNotSame($old, $fresh->secret);
        $this->assertSame($old, $fresh->previous_secret);
        $this->assertTrue($fresh->previous_secret_expires_at->equalTo(now()->addHours(24)));
        $this->artisan('lifeos:webhooks:rotate-secret 00000000-0000-4000-8000-000000000000')->assertFailed();
    }
}
