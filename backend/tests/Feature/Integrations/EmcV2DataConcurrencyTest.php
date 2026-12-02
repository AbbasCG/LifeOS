<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Identity\OwnerRefs;
use App\Models\IntegrationLink;
use App\Models\IntegrationOwnerRef;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PostgreSQL only, two independent processes, committed data (EMC V2 contract, section 14.3). A child process
 * (tests/Support/emc_v2_holder.php) holds a writer's locks in an open transaction until it sees, from a third connection, this process
 * blocked on one of them; nothing depends on a sleep.
 *
 *  - The backfill waits for an EMC event that holds the person's lock, then skips the link the event already wrote: the newer value stays.
 *  - Control: a copy that reads the plain value first and writes after the event overwrites the newer value. That is the loss the lock order
 *    and the remote_enc_ready check prevent, so the first proof cannot pass by accident.
 *  - Two first owner_refs for one connection at once give one owner_ref and no error.
 *
 * tearDown deletes every row of the tables used: run on a test database no other suite uses at the same time (CI runs the suite serially).
 */
class EmcV2DataConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks and concurrent transactions need PostgreSQL.');
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ($this->log !== '' && is_file($this->log)) {
            @unlink($this->log);
        }
        if (DB::getDriverName() === 'pgsql') {
            IntegrationLink::query()->delete();
            IntegrationOwnerRef::query()->delete();
            User::query()->delete();
        }
        parent::tearDown();
    }

    private function plainLink(User $user): IntegrationLink
    {
        $id = DB::table('integration_links')->insertGetId([
            'user_id' => $user->id, 'source' => 'emc', 'account_key' => 'default', 'external_id' => 'ops:1042', 'version' => 4, 'remote_state' => 'assigned',
            'remote_title' => 'Older plain title', 'remote_priority' => 'high', 'remote_url' => 'https://emc.example.com/tickets/old', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return IntegrationLink::findOrFail($id);
    }

    public function test_the_backfill_waits_for_an_emc_event_on_the_same_person_and_keeps_the_newer_value(): void
    {
        $user = User::factory()->create();
        $link = $this->plainLink($user);
        $this->startHolder(['emc-newer', $user->id, $link->id]);

        $this->artisan('lifeos:integrations:encrypt-links')->assertSuccessful();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertSame('committed', end($out));
        $fresh = $link->fresh();
        $this->assertSame(['Newer title from EMC', 'https://emc.example.com/tickets/new'], [$fresh->remoteTitle(), $fresh->remoteUrl()]);
        $this->assertSame(0, IntegrationLink::where('remote_enc_ready', false)->count());
    }

    public function test_control_a_copy_that_reads_before_the_lock_overwrites_the_newer_value(): void
    {
        $user = User::factory()->create();
        $link = $this->plainLink($user);
        $stale = $link->remote_title;   // read with no lock, before the event
        $this->startHolder(['emc-newer', $user->id, $link->id]);

        // Waits for the event's row lock, then writes the value it read earlier.
        DB::table('integration_links')->where('id', $link->id)->update(['remote_title_enc' => Crypt::encryptString($stale), 'remote_enc_ready' => true, 'remote_title' => null]);

        $out = $this->finishHolder();
        $this->assertWaited($out, 'integration_links');
        $this->assertSame('Older plain title', $link->fresh()->remoteTitle(), 'the newer value from EMC is lost without the lock order');
    }

    public function test_two_first_owner_refs_for_one_connection_at_once_give_one_and_no_error(): void
    {
        $user = User::factory()->create();
        $this->startHolder(['owner-ref', $user->id, 'ops']);

        // Inside a transaction, as lifeos:emc:create-endpoint calls it: the lost insert rolls back to its savepoint only, and the outer
        // transaction goes on (the write after it commits).
        $mine = DB::transaction(function () use ($user) {
            $ref = app(OwnerRefs::class)->ensure($user, 'emc', 'ops');
            $user->forceFill(['name' => 'After the race'])->save();

            return $ref;
        });

        $out = $this->finishHolder();
        $this->assertSame('After the race', $user->fresh()->name, 'the outer transaction was not aborted');
        $this->assertWaited($out, 'integration_owner_refs');
        $this->assertSame('committed', end($out));
        $this->assertSame([$mine->owner_ref], IntegrationOwnerRef::where('user_id', $user->id)->pluck('owner_ref')->all(), 'the one the other process created');
    }

    // ---- process helpers (same pattern as TaskMutationConcurrencyTest) --------------------------------------------------------------

    /** @param  list<int|string>  $args */
    private function startHolder(array $args): void
    {
        $command = [PHP_BINARY, base_path('tests/Support/emc_v2_holder.php'), ...array_map('strval', $args)];
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'WAITER_PID' => (string) DB::selectOne('select pg_backend_pid() as pid')->pid], array_filter([
            'DB_HOST' => config('database.connections.pgsql.host'), 'DB_PORT' => (string) config('database.connections.pgsql.port'), 'DB_DATABASE' => config('database.connections.pgsql.database'),
            'DB_USERNAME' => config('database.connections.pgsql.username'), 'DB_PASSWORD' => config('database.connections.pgsql.password'),
        ]));
        $this->log = sys_get_temp_dir().'/emc_v2_holder_'.getmypid().'.err';
        $this->process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->log, 'w']], $this->pipes, base_path(), $env);
        $this->assertIsResource($this->process, 'the holder process started');
        $read = [$this->pipes[1]];
        $write = $except = null;
        $line = stream_select($read, $write, $except, 90) ? fgets($this->pipes[1]) : false;
        $this->assertSame("locked\n", $line, "the holder is holding its locks in an open transaction; see {$this->log}");
    }

    /** @return list<string> */
    private function finishHolder(): array
    {
        $output = stream_get_contents($this->pipes[1]);
        proc_close($this->process);
        $this->process = null;

        return array_values(array_filter(explode("\n", (string) $output)));
    }

    /** @param  list<string>  $out */
    private function assertWaited(array $out, string $relation): void
    {
        $this->assertStringStartsWith('waiter ', $out[0] ?? '', 'this process really waited on a lock the holder held: '.json_encode($out));
        $waiter = json_decode(substr($out[0], 7), true)[0];
        $this->assertSame('Lock', $waiter['wait_event_type']);
        $this->assertStringContainsString($relation, $waiter['query'], 'the blocked statement: '.$waiter['query']);
    }
}
