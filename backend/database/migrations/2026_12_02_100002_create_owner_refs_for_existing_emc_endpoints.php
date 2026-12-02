<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EMC × LifeOS V2, PR-3 (V2 contract 6.3, 9.8): the signed Ping returns the connection's owner_ref and must write nothing, so every EMC
 * endpoint that existed before owner_refs were created with it gets one now. Data only, with no dependency on application classes (so a
 * later change to them cannot break a fresh migrate): one insert per connection that has none; an existing owner_ref is never changed.
 * Running it again changes nothing. The format matches App\Integrations\Identity\OwnerRefs::generate() ("own_" + 26 base32 characters).
 */
return new class extends Migration
{
    public function up(): void
    {
        $connections = DB::table('webhook_endpoints')->join('users', 'users.id', '=', 'webhook_endpoints.user_id')
            ->where('webhook_endpoints.provider_key', 'emc')->whereNotNull('webhook_endpoints.account_key')
            ->select('webhook_endpoints.user_id', 'webhook_endpoints.account_key')->distinct()->get();
        foreach ($connections as $connection) {
            DB::table('integration_owner_refs')->insertOrIgnore([
                'user_id' => $connection->user_id, 'provider_key' => 'emc', 'account_key' => $connection->account_key,
                'owner_ref' => self::ownerRef(), 'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // owner_ref is never removed (it would change the connection's identity); the table goes with its own migration.
    }

    private static function ownerRef(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(16)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits.'00', 5) as $group) {
            $out .= 'abcdefghijklmnopqrstuvwxyz234567'[bindec($group)];
        }

        return 'own_'.$out;
    }
};
