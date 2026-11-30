<?php

namespace App\Console\Commands;

use App\Models\IntegrationLink;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Moves the EMC copy of each link's title and URL from the plain columns into the encrypted ones (V2 contract, section 14.3).
 *
 * User by user, in transactions of at most 200 links: the user row first (the same lock an EMC event takes, so the two never interleave),
 * then that user's not-yet-moved links FOR UPDATE in id order. A link an EMC event already wrote encrypted (remote_enc_ready) is skipped, so
 * an older plain value can never overwrite a newer one. Safe to stop and run again: it only ever picks links that are not moved yet, and
 * moving one twice is impossible. Prints counts only, never content.
 */
class EncryptIntegrationLinks extends Command
{
    private const BATCH = 200;

    protected $signature = 'lifeos:integrations:encrypt-links {--dry-run : only count the links that still hold plain text}';

    protected $description = 'Encrypt the EMC copy (title, URL) of integration links that still hold it in plain text. Resumable and idempotent.';

    public function handle(): int
    {
        $pending = fn () => IntegrationLink::where('remote_enc_ready', false);
        if ($this->option('dry-run')) {
            $this->info(sprintf('%d link(s) of %d user(s) still hold plain text.', $pending()->count(), $pending()->distinct()->count('user_id')));

            return self::SUCCESS;
        }
        $moved = 0;
        $users = 0;
        foreach ($pending()->distinct()->orderBy('user_id')->pluck('user_id') as $userId) {
            $users++;
            do {
                $batch = DB::transaction(function () use ($userId) {
                    User::lockForOrdering((int) $userId);
                    $links = IntegrationLink::where('user_id', $userId)->where('remote_enc_ready', false)->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get();
                    foreach ($links as $link) {
                        $link->timestamps = false;   // not a change of content
                        $link->setRemoteContent($link->remote_title, $link->remote_url)->saveQuietly();
                    }

                    return $links->count();
                });
                $moved += $batch;
            } while ($batch === self::BATCH);
        }
        $left = $pending()->count();
        $this->info("Encrypted {$moved} link(s) of {$users} user(s); {$left} left in plain text.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
