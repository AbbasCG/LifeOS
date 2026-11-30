<?php

namespace App\Integrations\Identity;

use App\Models\IntegrationOwnerRef;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * owner_ref: "own_" and 26 lowercase base32 characters ([a-z2-7]) of 128 random bits. Not derived from the user id, the email or APP_KEY, so
 * it cannot be reversed or guessed and survives an APP_KEY rotation. One per (user, provider, account); never regenerated.
 */
class OwnerRefs
{
    public const PATTERN = '/\Aown_[a-z2-7]{26}\z/';

    /** The owner_ref of this connection, created on first use; an existing one is returned unchanged. */
    public function ensure(User $user, string $providerKey, string $accountKey): IntegrationOwnerRef
    {
        $find = fn () => IntegrationOwnerRef::where('user_id', $user->id)->where('provider_key', $providerKey)->where('account_key', $accountKey)->first();
        if ($existing = $find()) {
            return $existing;
        }
        try {
            // A savepoint inside a caller's transaction, so a lost race (unique index) does not abort it.
            return DB::transaction(fn () => IntegrationOwnerRef::create([
                'user_id' => $user->id, 'provider_key' => $providerKey, 'account_key' => $accountKey, 'owner_ref' => self::generate(),
            ]));
        } catch (UniqueConstraintViolationException $e) {
            // Another process created it first (or, in 2^-128 odds, the random value repeated: then try once more).
            return $find() ?? IntegrationOwnerRef::create([
                'user_id' => $user->id, 'provider_key' => $providerKey, 'account_key' => $accountKey, 'owner_ref' => self::generate(),
            ]);
        }
    }

    public static function generate(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(16)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= '00';   // 128 bits padded to 130 = 26 groups of 5
        $out = '';
        foreach (str_split($bits, 5) as $group) {
            $out .= 'abcdefghijklmnopqrstuvwxyz234567'[bindec($group)];
        }

        return 'own_'.$out;
    }
}
