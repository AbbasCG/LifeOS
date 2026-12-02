<?php

use App\Integrations\Emc\EmcWebhookHandler;
use App\Integrations\Identity\OwnerRefs;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Migrations\Migration;

/**
 * EMC × LifeOS V2, PR-3 (V2 contract 6.3, 9.8): the signed Ping returns the connection's owner_ref and must write nothing, so every EMC
 * endpoint that existed before owner_refs were created with it gets one now. Data only; one small insert per connection that has none
 * (an existing owner_ref is never changed). Running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $refs = app(OwnerRefs::class);
        WebhookEndpoint::where('provider_key', EmcWebhookHandler::PROVIDER)->whereNotNull('user_id')->whereNotNull('account_key')
            ->orderBy('id')->each(function (WebhookEndpoint $endpoint) use ($refs) {
                if ($user = User::find($endpoint->user_id)) {
                    $refs->ensure($user, EmcWebhookHandler::PROVIDER, (string) $endpoint->account_key);
                }
            });
    }

    public function down(): void
    {
        // owner_ref is never removed (it would change the connection's identity); the table goes with its own migration.
    }
};
