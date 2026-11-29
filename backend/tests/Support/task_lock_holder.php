<?php

/**
 * Child process of TaskMutationConcurrencyTest (PostgreSQL). It boots the real application on its own connection, runs one writer of a task
 * inside an outer transaction and keeps that transaction open until it sees the test process blocked on one of its locks, so the test can run a
 * second writer through the HTTP API and watch it wait. Nothing here depends on a sleep.
 *
 * Usage: php task_lock_holder.php <mode> <user id> <task id> [extra] [bound seconds]
 *   weekly-done     the app's own WeeklyReviewService::complete marking the task "done" (it completes it and creates the next occurrence).
 *   old-weekly-done what that service did before this fix: lock the task (no user lock), complete it, create the next occurrence. A writer
 *                   that skips the user lock, used to show that a task edit still reads the committed row.
 *   emc-order       an EMC event's lock order: user row, then the integration link (extra = link id) FOR UPDATE, then, once the test process
 *                   waits, the task FOR UPDATE and a title change.
 *   edit            user row, task FOR UPDATE, then priority "urgent" and a deadline two days later.
 *   edit-rollback   the same writes, then the transaction is rolled back.
 *   copy            user row, then a task with source_ref = extra (what a first "copy to LifeOS" writes).
 *
 * stdout lines: `locked`, `waiter <json>` (a backend blocked on a lock this transaction holds, seen from a THIRD connection), then `committed`,
 * `rolled back` or `error <SQLSTATE>` (for example 40P01 when PostgreSQL ended a deadlock by aborting this transaction).
 */

use App\Models\IntegrationLink;
use App\Models\Task;
use App\Models\User;
use App\Services\WeeklyReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

$base = dirname(__DIR__, 2);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $userId, $taskId] = $argv;
$extra = $argv[4] ?? '';
$bound = (int) ($argv[5] ?? 60);
config(['database.connections.monitor' => config('database.connections.pgsql'), 'queue.default' => 'null']);

$say = function (string $line): void {
    fwrite(STDOUT, $line."\n");
    fflush(STDOUT);
};
$waitForWaiter = function () use ($bound, $say): void {
    $holder = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    // Only the test process's own backend counts as the waiter (WAITER_PID), never some other session queued behind these locks.
    $only = (int) getenv('WAITER_PID');
    $deadline = microtime(true) + $bound;
    while (microtime(true) < $deadline) {
        $rows = DB::connection('monitor')->select("select pid, wait_event_type, wait_event, state, query from pg_stat_activity where wait_event_type = 'Lock' and ? = any (pg_blocking_pids(pid))".($only ? ' and pid = ?' : ''), array_filter([$holder, $only]));
        if ($rows) {
            $say('waiter '.json_encode($rows));

            return;
        }
        usleep(20000);
    }
};
$user = User::findOrFail((int) $userId);
$task = (int) $taskId;

try {
    DB::transaction(function () use ($mode, $user, $task, $extra, $say, $waitForWaiter) {
        switch ($mode) {
            case 'weekly-done':
                app(WeeklyReviewService::class)->complete($user, CarbonImmutable::parse($extra), ['decisions' => [$task => 'done']]);
                $say('locked');
                $waitForWaiter();
                break;
            case 'old-weekly-done':
                $row = Task::where('user_id', $user->id)->whereKey($task)->lockForUpdate()->firstOrFail();
                $row->update(['status' => 'completed', 'completed_at' => now()]);
                $row->createNextOccurrence();
                $say('locked');
                $waitForWaiter();
                break;
            case 'emc-order':
                User::lockForOrdering($user->id);
                IntegrationLink::whereKey((int) $extra)->lockForUpdate()->firstOrFail();
                $say('locked');
                $waitForWaiter();
                $row = Task::where('user_id', $user->id)->whereKey($task)->lockForUpdate()->first();
                $row?->forceFill(['title' => 'Title from EMC'])->saveQuietly();
                break;
            case 'edit':
            case 'edit-rollback':
                User::lockForOrdering($user->id);
                $row = Task::where('user_id', $user->id)->whereKey($task)->lockForUpdate()->firstOrFail();
                $row->update(['priority' => 'urgent', 'due_at' => $row->due_at?->addDays(2)]);
                $say('locked');
                $waitForWaiter();
                if ($mode === 'edit-rollback') {
                    throw new RuntimeException('roll back');
                }
                break;
            case 'copy':
                User::lockForOrdering($user->id);
                Task::create(['user_id' => $user->id, 'title' => 'Copied first', 'status' => 'todo', 'priority' => 'medium', 'source_ref' => $extra]);
                $say('locked');
                $waitForWaiter();
                break;
            default:
                throw new InvalidArgumentException("unknown mode {$mode}");
        }
    });
    $say('committed');
} catch (QueryException $e) {
    $say('error '.($e->errorInfo[0] ?? $e->getCode()));
} catch (RuntimeException $e) {
    $say($e->getMessage() === 'roll back' ? 'rolled back' : 'error '.$e->getMessage());
}
