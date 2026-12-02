<?php

namespace App\Console\Commands;

use App\Models\IntegrationLink;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Moves the EMC copy of each link's title and URL from the plain columns into the encrypted ones (V2 contract, section 14.3).
 *
 * User by user, in transactions of at most 200 links: the user row first (the same lock an EMC event takes, so the two never interleave),
 * then that user's not-yet-moved links FOR UPDATE in id order. A link an EMC event already wrote encrypted (remote_enc_ready) is skipped, so
 * an older plain value can never overwrite a newer one; plain text the previous code wrote back on such a link is only cleared. Safe to stop and run again: it only ever picks links that are not moved yet, and
 * moving one twice is impossible. Prints counts only, never content.
 */
class EncryptIntegrationLinks extends Command
{
    private const BATCH = 200;

    protected $signature = 'lifeos:integrations:encrypt-links {--dry-run : only count the links that still hold plain text}';

    protected $description = 'Encrypt the EMC copy (title, URL) of integration links that still hold it in plain text. Resumable and idempotent.';

    public function handle(): int
    {
        $pending = fn () => IntegrationLink::where(fn ($q) => self::needsWork($q));
        if ($this->option('dry-run')) {
            $this->info(sprintf('%d link(s) of %d user(s) still hold plain text.', $pending()->count(), $pending()->distinct()->count('user_id')));

            return self::SUCCESS;
        }
        $moved = 0;
        $users = 0;
        foreach ($pending()->distinct()->orderBy('user_id')->pluck('user_id') as $userId) {
            $users++;
            do {
                try {
                    $batch = $this->batch((int) $userId);
                } catch (ModelNotFoundException) {
                    break;   // the user was deleted meanwhile, and their links with them
                }
                $moved += $batch;
            } while ($batch === self::BATCH);
        }
        $left = $pending()->count();
        $this->info("Encrypted {$moved} link(s) of {$users} user(s); {$left} left in plain text.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** One transaction: the user row, then at most BATCH of their links that still need work, FOR UPDATE in id order. */
    private function batch(int $userId): int
    {
        return DB::transaction(function () use ($userId) {
            User::lockForOrdering((int) $userId);
            $links = IntegrationLink::where('user_id', $userId)->where(fn ($q) => self::needsWork($q))->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get();
            foreach ($links as $link) {
                $link->timestamps = false;   // not a change of content
                if ($link->remote_enc_ready) {
                    // Plain text written back by the previous code (a worker not yet restarted, a code rollback). The encrypted copy is
                    // the one read; the plain one only has to go.
                    $link->forceFill(['remote_title' => null, 'remote_url' => null])->saveQuietly();
                } else {
                    $link->setRemoteContent($link->remote_title, $link->remote_url)->saveQuietly();
                }
            }

            return $links->count();
        });
    }

    /** Not moved yet, or moved but holding plain text again. */
    private static function needsWork($query): void
    {
        $query->where('remote_enc_ready', false)
            ->orWhere(fn ($q) => $q->where('remote_enc_ready', true)->where(fn ($q) => $q->whereNotNull('remote_title')->orWhereNotNull('remote_url')));
    }
}
