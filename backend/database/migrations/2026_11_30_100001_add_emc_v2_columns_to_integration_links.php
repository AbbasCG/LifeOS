<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS V2, step 1a (V2 contract, sections 14.1 and 14.5): the new columns of integration_links. Purely additive, so the code
 * deployed before it keeps working: the assignment cycle (assignment_id, task_assignment_id, assignment_status), the schema the link has
 * seen, the status a sync close replaced, the snapshot fingerprint, and the EMC copy of title and URL encrypted (remote_*_enc, read only when
 * remote_enc_ready). remote_title, remote_state and remote_priority become nullable: a link first seen through a minimal "ended" event
 * carries no content.
 *
 * One table per migration (the legacy fill, owner refs, deliveries and endpoints follow in their own), so no lock is ever held on two tables
 * at once or across the fill. On PostgreSQL every statement is a catalogue change (no table rewrite) and waits at most lock_timeout for the
 * table: a busy table fails the deploy cleanly (everything rolls back) instead of queueing every request behind the migration.
 *
 * down() is for a manual rollback after a backup: it refuses while a link has no title, state or priority to put back, and otherwise writes
 * the decrypted EMC copy into the plain columns before the encrypted ones go.
 */
return new class extends Migration
{
    private const LINK_COLUMNS = ['assignment_id', 'task_assignment_id', 'assignment_status', 'schema_seen', 'status_before_sync_close', 'snapshot_sha256',
        'remote_title_enc', 'remote_url_enc', 'remote_enc_ready'];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        if (! Schema::hasColumn('integration_links', 'remote_enc_ready')) {
            Schema::table('integration_links', function (Blueprint $table) {
                $table->string('assignment_id', 120)->nullable();
                $table->string('task_assignment_id', 120)->nullable();
                $table->string('assignment_status', 10)->nullable();
                $table->smallInteger('schema_seen')->default(1);
                $table->string('status_before_sync_close', 20)->nullable();
                $table->char('snapshot_sha256', 64)->nullable();
                $table->text('remote_title_enc')->nullable();
                $table->text('remote_url_enc')->nullable();
                $table->boolean('remote_enc_ready')->default(false);
            });
        }
        Schema::table('integration_links', function (Blueprint $table) {
            $table->string('remote_state', 20)->nullable()->change();
            $table->string('remote_title', 500)->nullable()->change();
            $table->string('remote_priority', 10)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('integration_links', 'remote_enc_ready')) {
            // Refuse before writing anything: a link with no state, priority or title to put back cannot live in the previous schema.
            $empty = DB::table('integration_links')->where(fn ($q) => $q->whereNull('remote_state')->orWhereNull('remote_priority')
                ->orWhere(fn ($q) => $q->where('remote_enc_ready', true)->whereNull('remote_title_enc'))
                ->orWhere(fn ($q) => $q->where('remote_enc_ready', false)->whereNull('remote_title')))->count();
            if ($empty > 0) {
                throw new RuntimeException("{$empty} integration link(s) have no title, state or priority to put back (first seen through a V2 event); the previous schema cannot hold them. Restore the backup instead.");
            }
            // Put the EMC copy back where the previous code reads it before the encrypted columns go.
            $plain = fn (?string $encrypted): ?string => $encrypted === null ? null : Crypt::decryptString($encrypted);
            DB::table('integration_links')->where('remote_enc_ready', true)->orderBy('id')->chunkById(200, function ($links) use ($plain) {
                foreach ($links as $link) {
                    DB::table('integration_links')->where('id', $link->id)->update(['remote_title' => $plain($link->remote_title_enc), 'remote_url' => $plain($link->remote_url_enc)]);
                }
            });
            Schema::table('integration_links', function (Blueprint $table) {
                $table->string('remote_state', 20)->nullable(false)->change();
                $table->string('remote_title', 500)->nullable(false)->change();
                $table->string('remote_priority', 10)->nullable(false)->change();
            });
            Schema::table('integration_links', fn (Blueprint $table) => $table->dropColumn(self::LINK_COLUMNS));
        }
    }
};
