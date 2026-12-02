<?php

/**
 * Child process of EmcV2DataFoundationTest (PostgreSQL). Boots the real application on its own connection, takes the locks of one writer
 * inside an outer transaction, prints `locked`, and keeps the transaction open until it sees the test process blocked on one of its locks
 * (seen from a THIRD connection, only the test's own backend: WAITER_PID). Nothing depends on a sleep.
 *
 * Usage: php emc_v2_holder.php <mode> <user id> <arg> [bound seconds]
 *   emc-newer  what an EMC event does: the user row, then the link (arg = link id) FOR UPDATE, and EMC's newer title written encrypted.
 *   owner-ref  a first owner_ref for (user, emc, arg = account key), inserted and not yet committed.
 *
 * stdout: `locked`, `waiter <json>`, then `committed` or `error <SQLSTATE>`.
 */

use App\Integrations\Identity\OwnerRefs;
use App\Models\IntegrationLink;
use App\Models\IntegrationOwnerRef;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

$base = dirname(__DIR__, 2);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $userId, $arg] = $argv;
$bound = (int) ($argv[4] ?? 60);
config(['database.connections.monitor' => config('database.connections.pgsql'), 'queue.default' => 'null']);

$say = function (string $line): void {
    fwrite(STDOUT, $line."\n");
    fflush(STDOUT);
};
$waitForWaiter = function () use ($bound, $say): void {
    $holder = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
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

try {
    DB::transaction(function () use ($mode, $userId, $arg, $say, $waitForWaiter) {
        switch ($mode) {
            case 'emc-newer':
                User::lockForOrdering((int) $userId);
                $link = IntegrationLink::whereKey((int) $arg)->lockForUpdate()->firstOrFail();
                $link->setRemoteContent('Newer title from EMC', 'https://emc.example.com/tickets/new')->save();
                break;
            case 'owner-ref':
                IntegrationOwnerRef::create(['user_id' => (int) $userId, 'provider_key' => 'emc', 'account_key' => $arg, 'owner_ref' => OwnerRefs::generate()]);
                break;
            default:
                throw new InvalidArgumentException("unknown mode {$mode}");
        }
        $say('locked');
        $waitForWaiter();
    });
    $say('committed');
} catch (QueryException $e) {
    $say('error '.($e->errorInfo[0] ?? $e->getCode()));
}
