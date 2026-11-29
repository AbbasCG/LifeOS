<?php

namespace Tests\Feature;

use App\Models\CalendarAccount;
use App\Models\CalendarEvent;
use App\Models\ExternalTask;
use App\Models\IntegrationLink;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PostgreSQL only, with two independent processes and committed data. Every write to a task (or to a row that references one) takes the user
 * row first, then the rows it changes; the task is read FOR UPDATE before the values the write depends on.
 *
 * A child process (tests/Support/task_lock_holder.php, or hold_booking.php for a calendar booking) runs a real writer and keeps its transaction
 * open until it sees, from a third connection, this process blocked on one of its locks. This process then runs the second writer through the
 * HTTP API. Nothing depends on a sleep: the second writer can only continue after the first committed (or rolled back), and must then see the
 * committed row.
 *
 * The two control tests run the same race with the previous behaviour and show the defect really happens there (a second next occurrence,
 * a deadlock), so those proofs cannot pass by accident. The holder only reports this test's own backend as the waiter (WAITER_PID). These
 * tests commit real rows and tearDown deletes every row of the tables they use: run them on a test database no other suite uses at the
 * same time (CI runs the suite serially).
 */
class TaskMutationConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private const SLOT = ['starts_at' => '2027-02-03T09:00:00Z', 'ends_at' => '2027-02-03T09:30:00Z'];

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $log = '';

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
            CalendarEvent::query()->delete();
            ExternalTask::query()->delete();
            CalendarAccount::query()->delete();
            Task::query()->delete();
            User::query()->delete();
        }
        parent::tearDown();
    }

    // ---- completion -------------------------------------------------------------------------------------------------------------------

    public function test_a_manual_completion_while_the_weekly_review_completes_the_same_recurring_task_creates_one_next_occurrence(): void
    {
        [$user, $task] = $this->recurringTask();
        $this->startHolder('task_lock_holder.php', ['weekly-done', $user->id, $task->id, '2027-02-01']);

        $this->actingAs($user)->patchJson("/api/tasks/{$task->id}", ['status' => 'completed'])->assertOk();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertSame('committed', end($out));
        $this->assertSame(1, $this->nextOccurrences($task), 'the review created the next occurrence; the edit saw the completed task and did not add one');
        $this->assertSame('completed', $task->fresh()->status);
    }

    public function test_a_task_edit_reads_the_committed_row_even_when_the_other_writer_skips_the_user_lock(): void
    {
        // A writer that locks only the task (as the weekly review did before this change): the edit is not blocked by the user lock, but its
        // FOR UPDATE read of the task waits, so it sees "completed" and keeps the completion time instead of writing a second one.
        [$user, $task] = $this->recurringTask();
        $this->startHolder('task_lock_holder.php', ['old-weekly-done', $user->id, $task->id]);

        $this->actingAs($user)->patchJson("/api/tasks/{$task->id}", ['status' => 'completed'])->assertOk();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'tasks');
        $this->assertSame(1, $this->nextOccurrences($task));
    }

    public function test_control_without_the_row_lock_the_same_race_creates_a_second_next_occurrence(): void
    {
        [$user, $task] = $this->recurringTask();
        $this->startHolder('task_lock_holder.php', ['old-weekly-done', $user->id, $task->id]);

        // The previous edit: user lock, then an unlocked read, then the write.
        DB::transaction(function () use ($user, $task) {
            User::lockForOrdering($user->id);
            $row = Task::where('user_id', $user->id)->findOrFail($task->id);
            $wasComplete = $row->status === 'completed';
            $row->fill(['status' => 'completed', 'completed_at' => $row->completed_at ?? now()])->save();
            if (! $wasComplete) {
                $row->createNextOccurrence();
            }
        });

        $out = $this->finishHolder();
        $this->assertWaited($out, 'tasks');
        $this->assertSame(2, $this->nextOccurrences($task), 'the race is real: the stale read made the edit create a second next occurrence');
    }

    // ---- delete versus the EMC lock order ---------------------------------------------------------------------------------------------

    public function test_deleting_a_task_while_an_emc_event_holds_its_link_waits_and_does_not_deadlock(): void
    {
        [$user, $task, $link] = $this->linkedTask();
        $this->startHolder('task_lock_holder.php', ['emc-order', $user->id, $task->id, $link->id]);

        $this->actingAs($user)->deleteJson("/api/tasks/{$task->id}")->assertOk();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertSame('committed', end($out), 'the EMC side finished its own work first: '.json_encode($out));
        $this->assertNull(Task::find($task->id));
        $this->assertNotNull($link->fresh(), 'the link is kept');
        $this->assertNull($link->fresh()->task_id, 'and no longer points at the deleted task');
    }

    public function test_control_a_delete_without_the_user_lock_deadlocks_with_the_emc_lock_order(): void
    {
        [$user, $task, $link] = $this->linkedTask();
        $this->startHolder('task_lock_holder.php', ['emc-order', $user->id, $task->id, $link->id]);

        // The previous delete: the task row first, then (ON DELETE SET NULL) the link the EMC side already holds.
        $mine = null;
        try {
            Task::whereKey($task->id)->delete();
        } catch (QueryException $e) {
            $mine = $e->errorInfo[0] ?? null;
        }

        $out = $this->finishHolder();
        $this->assertWaited($out, 'tasks');   // the DELETE of the task, waiting for the link row the cascade must update
        $this->assertContains('40P01', [$mine, str_starts_with((string) end($out), 'error ') ? substr(end($out), 6) : null], 'PostgreSQL detected a deadlock and aborted one side: '.json_encode([$mine, $out]));
    }

    // ---- edits, booking, rollback, copy -----------------------------------------------------------------------------------------------

    public function test_a_title_edit_while_another_writer_changes_priority_and_deadline_keeps_both_changes(): void
    {
        [$user, $task] = $this->recurringTask();
        $due = $task->due_at;
        $this->startHolder('task_lock_holder.php', ['edit', $user->id, $task->id]);

        $this->actingAs($user)->patchJson("/api/tasks/{$task->id}", ['title' => 'My own title'])->assertOk()->assertJsonPath('data.priority', 'urgent');

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $fresh = $task->fresh();
        $this->assertSame(['My own title', 'urgent'], [$fresh->title, $fresh->priority]);
        $this->assertSame($due->addDays(2)->toIso8601String(), $fresh->due_at->toIso8601String());
    }

    public function test_a_writer_that_rolls_back_leaves_nothing_and_the_waiting_edit_then_applies(): void
    {
        [$user, $task] = $this->recurringTask();
        $before = $task->fresh();
        $this->startHolder('task_lock_holder.php', ['edit-rollback', $user->id, $task->id]);

        $this->actingAs($user)->patchJson("/api/tasks/{$task->id}", ['title' => 'After the rollback'])->assertOk();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertSame('rolled back', end($out));
        $fresh = $task->fresh();
        $this->assertSame(['After the rollback', $before->priority, $before->due_at->toIso8601String()], [$fresh->title, $fresh->priority, $fresh->due_at->toIso8601String()]);
    }

    public function test_editing_a_task_while_its_calendar_session_is_being_booked_waits_and_keeps_both(): void
    {
        [$user, $task] = $this->recurringTask();
        $this->startHolder('hold_booking.php', ['locked', $user->id, $task->id, self::SLOT['starts_at'], self::SLOT['ends_at']]);

        $this->actingAs($user)->patchJson("/api/tasks/{$task->id}", ['title' => 'Renamed while booked', 'priority' => 'high'])->assertOk();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertSame(['Renamed while booked', 'high'], [$task->fresh()->title, $task->fresh()->priority]);
        $this->assertSame(1, CalendarEvent::where('task_id', $task->id)->count(), 'the booked session is there and still linked');
    }

    public function test_deleting_a_task_while_its_session_is_being_booked_waits_and_keeps_the_session(): void
    {
        [$user, $task] = $this->recurringTask();
        $this->startHolder('hold_booking.php', ['locked', $user->id, $task->id, self::SLOT['starts_at'], self::SLOT['ends_at']]);

        $this->actingAs($user)->deleteJson("/api/tasks/{$task->id}")->assertOk();

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertNull(Task::find($task->id));
        $session = CalendarEvent::where('user_id', $user->id)->where('title', 'First booker')->sole();
        $this->assertNull($session->task_id, 'the calendar session is kept, no longer linked (the existing behaviour of deleting a scheduled task)');
    }

    public function test_two_copies_of_the_same_connected_item_at_once_give_one_task_and_no_error(): void
    {
        $user = $this->pgUser();
        $account = CalendarAccount::create(['user_id' => $user->id, 'provider' => 'google_tasks', 'external_account_id' => 'g', 'access_token' => 'a', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour(), 'status' => 'active']);
        $external = ExternalTask::create(['user_id' => $user->id, 'calendar_account_id' => $account->id, 'external_id' => 'L|1', 'title' => 'Renew', 'status' => 'open']);
        $this->startHolder('task_lock_holder.php', ['copy', $user->id, 0, $external->sourceRef('google_tasks')]);

        $this->actingAs($user)->postJson("/api/connected/tasks/{$external->id}/copy")->assertOk()->assertJsonPath('title', 'Copied first');

        $out = $this->finishHolder();
        $this->assertWaited($out, 'users');
        $this->assertSame(1, Task::where('user_id', $user->id)->where('source_ref', $external->sourceRef('google_tasks'))->count());
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------------------

    private function pgUser(): User
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks across connections are a PostgreSQL feature (SQLite serialises writers itself).');
        }

        return User::factory()->create();
    }

    /** @return array{0: User, 1: Task} */
    private function recurringTask(): array
    {
        $user = $this->pgUser();

        return [$user, Task::factory()->recurring('weekly')->create(['user_id' => $user->id, 'title' => 'Weekly report', 'priority' => 'medium', 'due_at' => now()->addDays(3)->setTime(17, 0)])];
    }

    /** @return array{0: User, 1: Task, 2: IntegrationLink} */
    private function linkedTask(): array
    {
        [$user, $task] = $this->recurringTask();
        $link = IntegrationLink::create(['user_id' => $user->id, 'source' => 'emc', 'account_key' => 'default', 'external_id' => 'ops:1042', 'task_id' => $task->id, 'version' => 1,
            'remote_state' => 'assigned', 'remote_title' => 'Weekly report', 'remote_priority' => 'medium']);

        return [$user, $task, $link];
    }

    private function nextOccurrences(Task $task): int
    {
        return Task::where('user_id', $task->user_id)->where('id', '!=', $task->id)->where('title', $task->title)->where('status', 'todo')->count();
    }

    /** @param  list<int|string>  $args */
    private function startHolder(string $script, array $args): void
    {
        $command = [PHP_BINARY, base_path("tests/Support/{$script}"), ...array_map('strval', $args)];
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'WAITER_PID' => (string) DB::selectOne('select pg_backend_pid() as pid')->pid], array_filter([
            'DB_HOST' => config('database.connections.pgsql.host'), 'DB_PORT' => (string) config('database.connections.pgsql.port'), 'DB_DATABASE' => config('database.connections.pgsql.database'),
            'DB_USERNAME' => config('database.connections.pgsql.username'), 'DB_PASSWORD' => config('database.connections.pgsql.password'),
        ]));
        $this->log = sys_get_temp_dir().'/task_lock_holder_'.getmypid().'.err';
        $this->process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->log, 'w']], $this->pipes, base_path(), $env);
        $this->assertIsResource($this->process, 'the holder process started');
        $read = [$this->pipes[1]];
        $write = $except = null;
        $line = stream_select($read, $write, $except, 90) ? fgets($this->pipes[1]) : false;
        $this->assertSame("locked\n", $line, "the holder is holding its locks in an open transaction; see {$this->log}");
    }

    /** @return list<string> what the holder printed after "locked" (it has exited by now) */
    private function finishHolder(): array
    {
        $output = stream_get_contents($this->pipes[1]);
        proc_close($this->process);
        $this->process = null;

        return array_values(array_filter(explode("\n", (string) $output)));
    }

    /**
     * The holder saw this process blocked on one of its locks before it went on, and the blocked statement touched $relation.
     *
     * @param  list<string>  $out
     */
    private function assertWaited(array $out, string $relation): void
    {
        $this->assertStringStartsWith('waiter ', $out[0] ?? '', 'this process really waited on a lock the holder held: '.json_encode($out));
        $waiter = json_decode(substr($out[0], 7), true)[0];
        $this->assertSame('Lock', $waiter['wait_event_type']);
        $this->assertStringContainsString($relation, $waiter['query'], 'the blocked statement: '.$waiter['query']);
    }
}
