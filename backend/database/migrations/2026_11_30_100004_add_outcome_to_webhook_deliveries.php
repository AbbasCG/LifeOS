<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS V2, step 1d (V2 contract 7.2, 14.1): outcome and error_code of a delivery, written from the V2 transport on. Old rows stay null
 * (read as "no result"). Nullable columns: a catalogue change on PostgreSQL that waits at most lock_timeout for the table, so a busy queue
 * fails the deploy cleanly instead of holding every incoming webhook behind it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        if (! Schema::hasColumn('webhook_deliveries', 'outcome')) {
            Schema::table('webhook_deliveries', function (Blueprint $table) {
                $table->string('outcome', 40)->nullable();
                $table->string('error_code', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('webhook_deliveries', 'outcome')) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropColumn(['outcome', 'error_code']));
        }
    }
};
