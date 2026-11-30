<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS V2, step 1 (docs: the V2 contract, sections 14.1 and 14.5). Purely additive, so the code deployed before it keeps working:
 *
 *  - integration_links: the assignment cycle (assignment_id, task_assignment_id, assignment_status), the schema the link has seen, the status
 *    a sync close replaced, the snapshot fingerprint, and the EMC copy of title and URL encrypted (remote_*_enc, read only when
 *    remote_enc_ready). remote_title, remote_state and remote_priority become nullable: a link first seen through a minimal "ended" event
 *    carries no content. Existing links get assignment_id = task_assignment_id = 'v1:legacy' (in batches; safe to run again).
 *  - integration_owner_refs: one stable, random owner_ref per user, provider and external account (survives secret rotation and endpoint
 *    replacement, removed only with the user).
 *  - webhook_deliveries: outcome and error_code (written from PR-3 on; old rows read as "no result").
 *  - webhook_endpoints: min_signature_version and min_schema_version, 1 for every existing endpoint (the V2 rules apply only to an EMC
 *    endpoint at 2, and none exists yet).
 *
 * Nothing is dropped and no type changes. On PostgreSQL every step is a catalogue change (nullable columns, constant defaults, DROP NOT NULL)
 * except the legacy fill, which only touches existing links. down() is for a manual rollback after a backup: it writes the decrypted EMC copy
 * back into the plain columns first, and refuses while a link has no plain title, state or priority to put back.
 */
return new class extends Migration
{
    private const LINK_COLUMNS = ['assignment_id', 'task_assignment_id', 'assignment_status', 'schema_seen', 'status_before_sync_close', 'snapshot_sha256',
        'remote_title_enc', 'remote_url_enc', 'remote_enc_ready'];

    public function up(): void
    {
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
        // Links written by the V1 parser belong to no V2 assignment cycle.
        DB::table('integration_links')->whereNull('assignment_id')->orderBy('id')->chunkById(500, function ($links) {
            DB::table('integration_links')->whereIn('id', $links->pluck('id'))->whereNull('assignment_id')
                ->update(['assignment_id' => 'v1:legacy', 'task_assignment_id' => DB::raw("coalesce(task_assignment_id, 'v1:legacy')")]);
        });

        if (! Schema::hasTable('integration_owner_refs')) {
            Schema::create('integration_owner_refs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('provider_key', 40);
                $table->string('account_key', 64);
                $table->char('owner_ref', 30)->unique();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['user_id', 'provider_key', 'account_key']);
            });
        }

        if (! Schema::hasColumn('webhook_deliveries', 'outcome')) {
            Schema::table('webhook_deliveries', function (Blueprint $table) {
                $table->string('outcome', 40)->nullable();
                $table->string('error_code', 40)->nullable();
            });
        }

        if (! Schema::hasColumn('webhook_endpoints', 'min_schema_version')) {
            Schema::table('webhook_endpoints', function (Blueprint $table) {
                $table->smallInteger('min_signature_version')->default(1);
                $table->smallInteger('min_schema_version')->default(1);
            });
        }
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
        Schema::dropIfExists('integration_owner_refs');
        if (Schema::hasColumn('webhook_deliveries', 'outcome')) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropColumn(['outcome', 'error_code']));
        }
        if (Schema::hasColumn('webhook_endpoints', 'min_schema_version')) {
            Schema::table('webhook_endpoints', fn (Blueprint $table) => $table->dropColumn(['min_signature_version', 'min_schema_version']));
        }
    }
};
