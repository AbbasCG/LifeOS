<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Webhooks\PermanentWebhookException;
use App\Integrations\Webhooks\WebhookEndpointService;
use App\Integrations\Webhooks\WebhookHandler;
use App\Integrations\Webhooks\WebhookVerifier;
use App\Jobs\ProcessWebhookDelivery;
use App\Models\User;
use App\Models\UserSetting;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * EMC × LifeOS V2, PR-3 (contract 7.3 to 7.5): what the job records with a delivery's final status. The public result and versions a handler
 * sets, and the error_code of a final failure: the handler's own for a permanent one, endpoint_disabled, temporary_failure
 * when temporary errors ran out. A delivery that is retried keeps no code. Recorded for every provider (a column only; nothing else reads it).
 */
class WebhookOutcomeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00', 'UTC'));
        config(['integrations.emc.allowed_url_hosts' => ['emc.example.com']]);
        $this->user = User::factory()->create();
        UserSetting::create(['user_id' => $this->user->id, 'preferences' => ['timezone' => 'Europe/Amsterdam', 'language' => 'en']]);
    }

    private function v1Emc(): array
    {
        return app(WebhookEndpointService::class)->create('emc', $this->user, 'EMC', requireEventId: true, accountKey: 'default');
    }

    private function sendV1(WebhookEndpoint $endpoint, string $secret, string $eventId, int $version): void
    {
        $raw = json_encode(['schema_version' => 1, 'event_id' => $eventId, 'type' => 'ticket.assigned', 'occurred_at' => now()->toIso8601ZuluString(), 'ticket' => [
            'external_id' => 'T-1', 'version' => $version, 'title' => 'Fix it', 'priority' => 'high', 'due_at' => null, 'due_date' => null, 'url' => null, 'assignee_id' => 'u-1',
        ]], JSON_UNESCAPED_SLASHES);
        $ts = now()->getTimestamp();
        $this->call('POST', '/api/webhooks/'.$endpoint->public_id, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_LIFEOS_TIMESTAMP' => (string) $ts, 'HTTP_X_LIFEOS_SIGNATURE' => WebhookVerifier::sign($secret, $ts, $raw), 'HTTP_X_LIFEOS_DELIVERY' => $eventId,
        ], $raw)->assertStatus(202);
    }

    private function row(string $id): array
    {
        return WebhookDelivery::where('delivery_id', $id)->sole()->only(['status', 'outcome', 'event_version', 'applied_version', 'error_code']);
    }

    public function test_an_emc_v1_event_records_applied_or_stale_ignored_with_its_versions(): void
    {
        ['endpoint' => $endpoint, 'secret' => $secret] = $this->v1Emc();

        $this->sendV1($endpoint, $secret, 'evt-a', 3);
        $this->sendV1($endpoint, $secret, 'evt-b', 2);   // older than what the link holds

        $this->assertSame(['status' => 'processed', 'outcome' => 'applied', 'event_version' => 3, 'applied_version' => 3, 'error_code' => null], $this->row('evt-a'));
        $this->assertSame(['status' => 'processed', 'outcome' => 'stale_ignored', 'event_version' => 2, 'applied_version' => 3, 'error_code' => null], $this->row('evt-b'));
    }

    public function test_a_delivery_of_an_endpoint_disabled_after_acceptance_fails_with_endpoint_disabled(): void
    {
        ['endpoint' => $endpoint] = $this->v1Emc();
        $delivery = WebhookDelivery::create(['webhook_endpoint_id' => $endpoint->id, 'delivery_id' => 'evt-x', 'payload_sha256' => str_repeat('a', 64), 'size' => 2, 'payload' => '{}', 'status' => 'accepted', 'received_at' => now()]);
        $endpoint->forceFill(['enabled' => false])->save();
        (new ProcessWebhookDelivery($delivery->id))->handle();
        $this->assertSame(['failed', 'endpoint_disabled'], [$delivery->fresh()->status, $delivery->fresh()->error_code]);
    }

    public function test_a_handler_failure_records_its_code_only_when_it_is_final(): void
    {
        $owner = User::factory()->create();
        $endpoint = app(WebhookEndpointService::class)->create('custom', $owner, 'Custom')['endpoint'];
        $mode = new \ArrayObject(['permanent']);
        $this->app->bind('outcome.handler', fn () => new class($mode) implements WebhookHandler
        {
            public function __construct(private \ArrayObject $mode) {}

            public function supports(string $providerKey): bool
            {
                return $providerKey === 'custom';
            }

            public function handle(WebhookEndpoint $endpoint, WebhookDelivery $delivery): void
            {
                match ($this->mode[0]) {
                    'permanent' => throw new PermanentWebhookException('Unknown priority.', 'unknown_priority'),
                    'plain-permanent' => throw new PermanentWebhookException('Bad.'),
                    'unknown-code' => throw new PermanentWebhookException('Bad.', 'made_up'),
                    'temporary' => throw new RuntimeException('database busy'),
                    default => $delivery->forceFill(['outcome' => 'applied', 'event_version' => 4, 'applied_version' => 4]),
                };
            }
        });
        $this->app->tag('outcome.handler', 'integrations.webhook_handlers');
        $run = function (string $id) use ($endpoint) {
            $delivery = WebhookDelivery::create(['webhook_endpoint_id' => $endpoint->id, 'delivery_id' => $id, 'payload_sha256' => str_repeat('b', 64), 'size' => 2, 'payload' => '{}', 'status' => 'accepted', 'received_at' => now()]);
            (new ProcessWebhookDelivery($delivery->id))->handle();   // no queue job: final at once, like the synchronous queue

            return $delivery->fresh()->only(['status', 'outcome', 'error_code', 'applied_version']);
        };

        $this->assertSame(['status' => 'failed', 'outcome' => null, 'error_code' => 'unknown_priority', 'applied_version' => null], $run('d1'));
        $mode[0] = 'plain-permanent';
        $this->assertSame('invalid_payload', $run('d2')['error_code'], 'a permanent failure without its own code');
        $mode[0] = 'unknown-code';
        $this->assertSame('internal_error', $run('d2b')['error_code'], 'a code outside the documented list');
        $mode[0] = 'temporary';
        $this->assertSame('temporary_failure', $run('d3')['error_code']);
        $mode[0] = 'ok';
        $this->assertSame(['status' => 'processed', 'outcome' => 'applied', 'error_code' => null, 'applied_version' => 4], $run('d4'));
    }
}
