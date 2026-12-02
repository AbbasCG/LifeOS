<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS V2, PR-3 (V2 contract 7.4): the ticket version a delivery carried and the version LifeOS held after processing it, so the
 * Delivery Status API can confirm a delivery (applied_version) after its payload is gone. Nullable: old rows and other providers read as
 * "unknown". A catalogue change on PostgreSQL that waits at most lock_timeout for the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
        if (! Schema::hasColumn('webhook_deliveries', 'event_version')) {
            Schema::table('webhook_deliveries', function (Blueprint $table) {
                $table->unsignedBigInteger('event_version')->nullable();
                $table->unsignedBigInteger('applied_version')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('webhook_deliveries', 'event_version')) {
            Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropColumn(['event_version', 'applied_version']));
        }
    }
};
