<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EMC × LifeOS V2, step 1c (V2 contract 9.8): one stable, random owner_ref per user, provider and external account. It lives apart from
 * webhook_endpoints, so a secret rotation or a replaced endpoint keeps it; it goes only with the user. A new table: no lock on any existing one
 * beyond the foreign key's brief share lock on users.
 */
return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_owner_refs');
    }
};
