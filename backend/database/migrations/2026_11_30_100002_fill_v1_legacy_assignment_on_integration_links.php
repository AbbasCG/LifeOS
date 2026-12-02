<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EMC × LifeOS V2, step 1b: links written by the V1 parser belong to no V2 assignment cycle, so they get assignment_id =
 * task_assignment_id = 'v1:legacy' (V2 contract 3.4 and 14.2). Data only, outside a migration-wide transaction: each batch of 500 commits on
 * its own and holds its row locks for one statement, so it never waits behind (or holds up) an EMC event. Running it again changes nothing;
 * a link that already has a cycle keeps it.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::table('integration_links')->whereNull('assignment_id')->orderBy('id')->chunkById(500, function ($links) {
            DB::table('integration_links')->whereIn('id', $links->pluck('id'))->whereNull('assignment_id')
                ->update(['assignment_id' => 'v1:legacy', 'task_assignment_id' => DB::raw("coalesce(task_assignment_id, 'v1:legacy')")]);
        });
    }

    public function down(): void
    {
        // Nothing to undo: the columns go with the previous migration's down().
    }
};
