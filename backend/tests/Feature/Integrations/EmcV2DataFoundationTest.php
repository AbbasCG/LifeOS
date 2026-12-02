<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Identity\OwnerRefs;
use App\Integrations\Webhooks\WebhookEndpointService;
use App\Models\IntegrationLink;
use App\Models\IntegrationOwnerRef;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * EMC × LifeOS V2, PR-2: the data foundation (contract sections 9.8, 12, 14). The migration, the encrypted EMC copy in links with its
 * dual read and write, the resumable backfill, owner_ref, and the per-provider retention. Nothing here creates or changes a live endpoint's
 * behaviour: V1, n8n and generic endpoints are covered unchanged by their own tests.
 */
class EmcV2DataFoundationTest extends TestCase
{
    use RefreshDatabase;

    /** The V2 data migrations, in the order they run. */
    private const MIGRATIONS = [
        'links' => 'database/migrations/2026_11_30_100001_add_emc_v2_columns_to_integration_links.php',
        'legacy' => 'database/migrations/2026_11_30_100002_fill_v1_legacy_assignment_on_integration_links.php',
        'owner_refs' => 'database/migrations/2026_11_30_100003_create_integration_owner_refs_table.php',
        'deliveries' => 'database/migrations/2026_11_30_100004_add_outcome_to_webhook_deliveries.php',
        'endpoints' => 'database/migrations/2026_11_30_100005_add_min_versions_to_webhook_endpoints.php',
    ];

    private function legacyLink(User $user, string $externalId, array $over = []): IntegrationLink
    {
        // Exactly what the V1 code wrote before this change: plain title and URL, no V2 columns set.
        $id = DB::table('integration_links')->insertGetId(array_merge([
            'user_id' => $user->id, 'source' => 'emc', 'account_key' => 'default', 'external_id' => $externalId, 'version' => 3,
            'remote_state' => 'assigned', 'remote_title' => "Title of {$externalId}", 'remote_priority' => 'high', 'remote_url' => "https://emc.example.com/tickets/{$externalId}",
            'created_at' => now(), 'updated_at' => now(),
        ], $over));

        return IntegrationLink::findOrFail($id);
    }

    /** Every column of the link as stored, the way a database dump or a raw SELECT would show it. */
    private function rawRow(IntegrationLink $link): string
    {
        return json_encode(DB::table('integration_links')->where('id', $link->id)->first(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function migration(string $step): object
    {
        return require base_path(self::MIGRATIONS[$step]);
    }

    private function migrateAll(): void
    {
        foreach (array_keys(self::MIGRATIONS) as $step) {
            $this->migration($step)->up();
        }
    }

    private function rollBackAll(): void
    {
        foreach (array_reverse(array_keys(self::MIGRATIONS)) as $step) {
            $this->migration($step)->down();
        }
    }

    // ---- schema ------------------------------------------------------------------------------------------------------------------------

    public function test_the_migration_adds_the_v2_columns_and_tables_with_their_defaults(): void
    {
        foreach (['assignment_id', 'task_assignment_id', 'assignment_status', 'schema_seen', 'status_before_sync_close', 'snapshot_sha256', 'remote_title_enc', 'remote_url_enc', 'remote_enc_ready'] as $column) {
            $this->assertTrue(Schema::hasColumn('integration_links', $column), $column);
        }
        $this->assertTrue(Schema::hasTable('integration_owner_refs'));
        $this->assertTrue(Schema::hasColumns('webhook_deliveries', ['outcome', 'error_code']));
        $this->assertTrue(Schema::hasColumns('webhook_endpoints', ['min_signature_version', 'min_schema_version']));

        $user = User::factory()->create();
        ['endpoint' => $endpoint] = app(WebhookEndpointService::class)->create('n8n', $user, 'n8n');
        $endpoint->refresh();
        $this->assertSame([1, 1], [(int) $endpoint->min_signature_version, (int) $endpoint->min_schema_version], 'every endpoint starts on V1 rules');
        $delivery = WebhookDelivery::create(['webhook_endpoint_id' => $endpoint->id, 'delivery_id' => 'd-1', 'payload_sha256' => str_repeat('a', 64), 'size' => 2]);
        $this->assertSame([null, null], [$delivery->fresh()->outcome, $delivery->fresh()->error_code]);

        $link = $this->legacyLink($user, 'ops:1');
        $this->assertSame([1, false], [$link->schema_seen, $link->remote_enc_ready]);
    }

    public function test_the_three_content_columns_accept_null_for_a_link_without_content(): void
    {
        $user = User::factory()->create();
        $link = $this->legacyLink($user, 'ops:2', ['remote_title' => null, 'remote_state' => null, 'remote_priority' => null, 'remote_url' => null]);

        $this->assertSame([null, null, null], [$link->remote_title, $link->remote_state, $link->remote_priority]);
    }

    public function test_existing_links_are_filled_with_v1_legacy_and_running_the_migration_again_changes_nothing(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyLink($user, 'ops:3');
        $v2 = $this->legacyLink($user, 'ops:4', ['assignment_id' => 'asg_9', 'task_assignment_id' => 'asg_8']);
        $this->assertNull($old->assignment_id, 'a row as the previous code wrote it');

        $this->migrateAll();
        $this->migrateAll();

        $this->assertSame(['v1:legacy', 'v1:legacy'], [$old->fresh()->assignment_id, $old->fresh()->task_assignment_id]);
        $this->assertSame(['asg_9', 'asg_8'], [$v2->fresh()->assignment_id, $v2->fresh()->task_assignment_id], 'a link that already has a cycle keeps it');
        $this->assertSame('Title of ops:3', $old->fresh()->remoteTitle());
    }

    public function test_rolling_back_puts_the_decrypted_emc_copy_back_in_the_plain_columns_and_rolling_forward_again_keeps_it(): void
    {
        $user = User::factory()->create();
        $encrypted = $this->legacyLink($user, 'ops:5');
        $encrypted->setRemoteContent('Encrypted title', 'https://emc.example.com/tickets/5')->save();
        $plain = $this->legacyLink($user, 'ops:6');

        $this->rollBackAll();

        $this->assertFalse(Schema::hasColumn('integration_links', 'remote_enc_ready'));
        $this->assertFalse(Schema::hasTable('integration_owner_refs'));
        $this->assertFalse(Schema::hasColumn('webhook_endpoints', 'min_schema_version'));
        $rows = DB::table('integration_links')->orderBy('id')->get(['remote_title', 'remote_url'])->map(fn ($r) => [$r->remote_title, $r->remote_url])->all();
        $this->assertSame([['Encrypted title', 'https://emc.example.com/tickets/5'], ['Title of ops:6', 'https://emc.example.com/tickets/ops:6']], $rows);

        $this->migrateAll();

        $this->assertSame('Encrypted title', $encrypted->fresh()->remoteTitle(), 'back to the plain columns, readable by the previous code and this one');
        $this->assertSame('Title of ops:6', $plain->fresh()->remoteTitle());
        $this->artisan('lifeos:integrations:encrypt-links')->assertSuccessful();
        $this->assertSame('Encrypted title', $encrypted->fresh()->remoteTitle());
    }

    public function test_rolling_back_refuses_while_a_link_has_no_plain_title_state_or_priority_to_put_back(): void
    {
        $user = User::factory()->create();
        $encrypted = $this->legacyLink($user, 'ops:7a');
        $encrypted->setRemoteContent('Stays encrypted', null)->save();
        $this->legacyLink($user, 'ops:7', ['remote_title' => null, 'remote_state' => null, 'remote_priority' => null]);

        try {
            $this->migration('links')->down();
            $this->fail('the rollback must refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Restore the backup', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('integration_links', 'remote_enc_ready'), 'nothing was dropped');
        $this->assertNull(DB::table('integration_links')->where('id', $encrypted->id)->value('remote_title'), 'nothing was decrypted back before the refusal');
    }

    // ---- the encrypted EMC copy ---------------------------------------------------------------------------------------------------------

    public function test_a_link_written_before_encryption_is_read_from_its_plain_columns(): void
    {
        $link = $this->legacyLink(User::factory()->create(), 'ops:8');

        $this->assertSame(['Title of ops:8', 'https://emc.example.com/tickets/ops:8'], [$link->remoteTitle(), $link->remoteUrl()]);
    }

    public function test_writing_the_emc_copy_encrypts_it_and_clears_the_plain_text_in_the_same_write(): void
    {
        $link = $this->legacyLink(User::factory()->create(), 'ops:9');

        $link->setRemoteContent('Fix the projector in room 2.14 — «urgent»', 'https://emc.example.com/tickets/9')->save();

        $fresh = $link->fresh();
        $this->assertSame(['Fix the projector in room 2.14 — «urgent»', 'https://emc.example.com/tickets/9', true], [$fresh->remoteTitle(), $fresh->remoteUrl(), $fresh->remote_enc_ready]);
        $raw = $this->rawRow($link);
        foreach (['projector', 'urgent', 'emc.example.com', 'tickets/9'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, 'no EMC content in the stored row');
        }
        $this->assertNull(DB::table('integration_links')->where('id', $link->id)->value('remote_title'));
    }

    public function test_neither_emc_content_nor_owner_ref_leaves_through_serialisation(): void
    {
        $user = User::factory()->create();
        $link = $this->legacyLink($user, 'ops:12');
        $link->setRemoteContent('Hidden title', 'https://emc.example.com/hidden')->save();
        $ref = app(OwnerRefs::class)->ensure($user, 'emc', 'default');

        $json = $link->fresh()->toJson().json_encode($ref->fresh()->toArray());

        foreach (['Hidden title', 'emc.example.com/hidden', 'Title of ops:12', $ref->owner_ref] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_an_intended_null_is_read_as_null_and_never_falls_back_to_the_plain_column(): void
    {
        $link = $this->legacyLink(User::factory()->create(), 'ops:10');
        $link->setRemoteContent('Title', null)->save();
        // Even if something wrote plain text back afterwards, a ready link reads only its encrypted columns.
        DB::table('integration_links')->where('id', $link->id)->update(['remote_url' => 'https://stale.example.com']);

        $this->assertNull($link->fresh()->remoteUrl());
    }

    public function test_a_link_attached_to_an_emc_endpoint_stores_the_emc_copy_encrypted(): void
    {
        $user = User::factory()->create();
        ['endpoint' => $endpoint] = app(WebhookEndpointService::class)->create('emc', $user, 'EMC', requireEventId: true, accountKey: 'default');
        $link = new IntegrationLink(['user_id' => $user->id, 'source' => 'emc', 'account_key' => 'default', 'external_id' => 'T-1', 'webhook_endpoint_id' => $endpoint->id, 'remote_state' => 'assigned', 'remote_priority' => 'low']);
        $link->setRemoteContent('Secret ticket title', 'https://emc.example.com/t/1')->save();

        $this->assertStringNotContainsString('Secret ticket title', $this->rawRow($link));
        $this->assertSame('Secret ticket title', $link->fresh()->remoteTitle());
    }

    public function test_the_encrypted_copy_stays_readable_after_an_app_key_rotation_with_the_previous_key_kept(): void
    {
        $link = $this->legacyLink(User::factory()->create(), 'ops:11');
        $link->setRemoteContent('Before the rotation', null)->save();
        $oldKey = config('app.key');
        $newKey = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));

        $this->rotateAppKey($newKey, []);
        try {
            $link->fresh()->remoteTitle();
            $this->fail('without the previous key the old value cannot be read');
        } catch (DecryptException) {
        }

        $this->rotateAppKey($newKey, [$oldKey]);

        $this->assertSame('Before the rotation', $link->fresh()->remoteTitle(), 'APP_PREVIOUS_KEYS keeps old values readable');
        $link->fresh()->setRemoteContent('After the rotation', null)->save();
        $this->assertSame('After the rotation', $link->fresh()->remoteTitle());
    }

    // ---- backfill ----------------------------------------------------------------------------------------------------------------------

    public function test_the_backfill_encrypts_every_plain_link_in_batches_and_leaves_no_emc_content_in_plain_text(): void
    {
        $users = User::factory()->count(2)->create();
        foreach (range(1, 230) as $i) {   // more than one batch of 200 for the first user
            $this->legacyLink($users[0], "ops:a{$i}");
        }
        $this->legacyLink($users[1], 'ops:b1', ['remote_url' => null]);
        $updatedAt = IntegrationLink::where('external_id', 'ops:a1')->value('updated_at');

        $this->artisan('lifeos:integrations:encrypt-links')
            ->expectsOutputToContain('Encrypted 231 link(s) of 2 user(s); 0 left in plain text.')->assertSuccessful();

        $this->assertSame(0, IntegrationLink::where('remote_enc_ready', false)->count());
        $this->assertSame(0, DB::table('integration_links')->whereNotNull('remote_title')->orWhereNotNull('remote_url')->count());
        $this->assertSame(0, DB::table('integration_links')->where('remote_title_enc', 'like', '%Title of%')->count());
        $this->assertSame(['Title of ops:a17', 'https://emc.example.com/tickets/ops:a17'], [IntegrationLink::where('external_id', 'ops:a17')->first()->remoteTitle(), IntegrationLink::where('external_id', 'ops:a17')->first()->remoteUrl()]);
        $this->assertNull(IntegrationLink::where('external_id', 'ops:b1')->first()->remoteUrl());
        $this->assertEquals($updatedAt, IntegrationLink::where('external_id', 'ops:a1')->value('updated_at'), 'moving the copy is not a content change');
    }

    public function test_running_the_backfill_again_changes_nothing_and_a_stopped_run_resumes(): void
    {
        $user = User::factory()->create();
        $first = $this->legacyLink($user, 'ops:c1');
        $this->legacyLink($user, 'ops:c2');
        // A stopped run: one link already moved, one not.
        $first->setRemoteContent($first->remote_title, $first->remote_url)->save();
        $cipher = DB::table('integration_links')->where('id', $first->id)->value('remote_title_enc');

        $this->artisan('lifeos:integrations:encrypt-links')->expectsOutputToContain('Encrypted 1 link(s) of 1 user(s); 0 left')->assertSuccessful();
        $this->artisan('lifeos:integrations:encrypt-links')->expectsOutputToContain('Encrypted 0 link(s) of 0 user(s); 0 left')->assertSuccessful();

        $this->assertSame($cipher, DB::table('integration_links')->where('id', $first->id)->value('remote_title_enc'), 'a moved link is never rewritten');
        $this->assertSame(['Title of ops:c1', 'Title of ops:c2'], IntegrationLink::orderBy('id')->get()->map->remoteTitle()->all());
    }

    public function test_the_backfill_never_overwrites_a_newer_value_an_emc_event_already_wrote_encrypted(): void
    {
        $link = $this->legacyLink(User::factory()->create(), 'ops:d1');
        $link->setRemoteContent('Newer from EMC', null)->save();
        // A plain value left behind (e.g. written by the previous code during a rollout) is older than the encrypted one.
        DB::table('integration_links')->where('id', $link->id)->update(['remote_title' => 'Older plain title']);

        $this->artisan('lifeos:integrations:encrypt-links --dry-run')->expectsOutput('1 link(s) of 1 user(s) still hold plain text.')->assertSuccessful();
        $this->artisan('lifeos:integrations:encrypt-links')->expectsOutputToContain('0 left in plain text')->assertSuccessful();

        $this->assertSame('Newer from EMC', $link->fresh()->remoteTitle());
        $this->assertNull(DB::table('integration_links')->where('id', $link->id)->value('remote_title'), 'the plain text the previous code wrote back is cleared');
    }

    public function test_the_dry_run_counts_without_changing_or_printing_content(): void
    {
        $this->legacyLink(User::factory()->create(), 'ops:e1');

        $this->artisan('lifeos:integrations:encrypt-links --dry-run')
            ->expectsOutput('1 link(s) of 1 user(s) still hold plain text.')
            ->doesntExpectOutputToContain('Title of')->assertSuccessful();
        $this->assertSame(1, IntegrationLink::where('remote_enc_ready', false)->count());
    }

    // ---- owner_ref ---------------------------------------------------------------------------------------------------------------------

    public function test_owner_ref_is_random_well_formed_and_not_derived_from_the_user(): void
    {
        $refs = collect(range(1, 200))->map(fn () => OwnerRefs::generate());
        $this->assertCount(200, $refs->unique());
        foreach ($refs as $ref) {
            $this->assertMatchesRegularExpression(OwnerRefs::PATTERN, $ref);
        }
        $user = User::factory()->create(['email' => 'person@example.com']);
        $ref = app(OwnerRefs::class)->ensure($user, 'emc', 'default')->owner_ref;
        foreach ([(string) $user->id, 'person', 'example'] as $part) {
            $this->assertStringNotContainsString($part, substr($ref, 4));
        }
    }

    public function test_the_emc_endpoint_command_creates_the_owner_ref_and_keeps_it_through_rotation_replacement_and_an_app_key_change(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $this->artisan('lifeos:emc:create-endpoint owner@example.com --account=ops')->doesntExpectOutputToContain('own_')->assertSuccessful();
        $ref = IntegrationOwnerRef::where('user_id', $user->id)->sole();
        $this->assertSame(['emc', 'ops'], [$ref->provider_key, $ref->account_key]);
        $this->assertMatchesRegularExpression(OwnerRefs::PATTERN, $ref->owner_ref);

        $endpoint = WebhookEndpoint::where('user_id', $user->id)->sole();
        app(WebhookEndpointService::class)->rotate($endpoint);
        $this->assertSame($ref->owner_ref, IntegrationOwnerRef::where('user_id', $user->id)->sole()->owner_ref, 'secret rotation');

        $endpoint->delete();
        $this->artisan('lifeos:emc:create-endpoint owner@example.com --account=ops')->assertSuccessful();
        $this->assertNotSame($endpoint->public_id, WebhookEndpoint::where('user_id', $user->id)->sole()->public_id);
        $this->assertSame($ref->owner_ref, IntegrationOwnerRef::where('user_id', $user->id)->sole()->owner_ref, 'a replaced endpoint');

        $this->rotateAppKey('base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc')), [config('app.key')]);
        $this->assertSame($ref->owner_ref, app(OwnerRefs::class)->ensure($user, 'emc', 'ops')->owner_ref, 'an APP_KEY rotation');
    }

    public function test_owner_ref_differs_per_account_and_per_user_and_goes_only_with_the_user(): void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $refs = app(OwnerRefs::class);
        $aOps = $refs->ensure($a, 'emc', 'ops')->owner_ref;
        $aHr = $refs->ensure($a, 'emc', 'hr')->owner_ref;
        $bOps = $refs->ensure($b, 'emc', 'ops')->owner_ref;

        $this->assertCount(3, array_unique([$aOps, $aHr, $bOps]));
        $this->assertSame($aOps, $refs->ensure($a, 'emc', 'ops')->owner_ref, 'never regenerated');

        $a->delete();
        $this->assertSame([$bOps], IntegrationOwnerRef::pluck('owner_ref')->all());
    }

    public function test_a_failed_endpoint_creation_leaves_no_owner_ref(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $this->artisan('lifeos:emc:create-endpoint owner@example.com --account=ops')->assertSuccessful();
        $this->artisan('lifeos:emc:create-endpoint owner@example.com --account=ops')->assertFailed();
        $this->artisan('lifeos:emc:create-endpoint owner@example.com --account=BAD!')->assertFailed();

        $this->assertSame(1, IntegrationOwnerRef::where('user_id', $user->id)->count());
    }

    // ---- retention ---------------------------------------------------------------------------------------------------------------------

    /** @return array<string, WebhookDelivery> deliveries of every kind of endpoint, received $days ago */
    private function deliveriesAged(int $days): array
    {
        $user = User::factory()->create();
        $service = app(WebhookEndpointService::class);
        $endpoints = [
            'emc_v2' => $service->create('emc', $user, 'EMC v2', true, 'v2')['endpoint'],
            'emc_v1' => $service->create('emc', $user, 'EMC v1', true, 'v1')['endpoint'],
            'n8n' => $service->create('n8n', $user, 'n8n')['endpoint'],
        ];
        $endpoints['emc_v2']->forceFill(['min_schema_version' => 2, 'min_signature_version' => 2])->save();
        $out = [];
        foreach ($endpoints as $kind => $endpoint) {
            foreach (['failed', 'processed'] as $status) {
                $out["{$kind}_{$status}"] = WebhookDelivery::create([
                    'webhook_endpoint_id' => $endpoint->id, 'delivery_id' => "{$kind}-{$status}-{$days}", 'payload_sha256' => str_repeat('b', 64), 'size' => 9,
                    'payload' => $status === 'failed' ? '{"x":1}' : null, 'status' => $status, 'received_at' => now()->subDays($days),
                ]);
            }
        }

        return $out;
    }

    public function test_emc_v2_deliveries_are_kept_thirty_days_and_every_other_endpoint_keeps_its_seven(): void
    {
        $eight = $this->deliveriesAged(8);
        $thirtyOne = $this->deliveriesAged(31);

        $deleted = app(WebhookEndpointService::class)->prune();

        $kept = fn (array $set) => collect($set)->filter(fn ($d) => WebhookDelivery::whereKey($d->id)->exists())->keys()->sort()->values()->all();
        $this->assertSame(['emc_v2_failed', 'emc_v2_processed'], $kept($eight), 'only the V2 EMC endpoint keeps an 8-day-old delivery');
        $this->assertSame([], $kept($thirtyOne));
        $this->assertSame(10, $deleted);
    }

    public function test_the_payload_of_a_failed_emc_v2_delivery_is_emptied_after_seven_days_and_nothing_else_is(): void
    {
        $six = $this->deliveriesAged(6);
        $eight = $this->deliveriesAged(8);

        $purged = app(WebhookEndpointService::class)->purgeFailedPayloads(batch: 1);

        $this->assertSame(1, $purged);
        $this->assertNull($eight['emc_v2_failed']->fresh()->payload);
        $this->assertSame('failed', $eight['emc_v2_failed']->fresh()->status, 'the row and its status stay');
        $this->assertNotNull($six['emc_v2_failed']->fresh()->payload);
        $this->assertNotNull($eight['emc_v1_failed']->fresh()->payload, 'a V1 EMC endpoint is unchanged');
        $this->assertNotNull($eight['n8n_failed']->fresh()->payload, 'n8n is unchanged');
    }

    public function test_the_daily_prune_command_reports_the_emptied_payloads(): void
    {
        $this->deliveriesAged(8);

        $this->artisan('lifeos:integrations:prune')->expectsOutputToContain('emptied 1 failed delivery payload(s)')->assertSuccessful();
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------------------------

    /** @param  list<string>  $previous */
    private function rotateAppKey(string $key, array $previous): void
    {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        Model::encryptUsing(null);
    }
}
