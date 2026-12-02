<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS V2, step 1e (V2 contract 0.1, 14.4): the lowest signature and schema version an endpoint accepts. Every existing endpoint gets
 * 1, so V1, n8n and generic endpoints behave as before; the V2 rules apply only to an EMC endpoint set to 2, and none exists. Columns with a
 * constant default: a catalogue change on PostgreSQL, waiting at most lock_timeout for the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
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
        if (Schema::hasColumn('webhook_endpoints', 'min_schema_version')) {
            Schema::table('webhook_endpoints', fn (Blueprint $table) => $table->dropColumn(['min_signature_version', 'min_schema_version']));
        }
    }
};
