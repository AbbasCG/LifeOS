<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One external item (an EMC ticket first) linked to the LifeOS task created for it. See docs/EMC_INTEGRATION.md.
 * Written only by the integration (never mass-assigned from a request).
 *
 * The EMC copy of the ticket's title and link is stored encrypted (remote_title_enc, remote_url_enc). remote_enc_ready says which columns
 * hold it: true, the encrypted ones (even when null, which then means "no value"); false, the plain remote_title and remote_url of a link
 * written before encryption, until lifeos:integrations:encrypt-links moves it. Read through remoteTitle() / remoteUrl() and write through
 * setRemoteContent(), never the columns directly. The task itself belongs to the person and is not encrypted.
 */
class IntegrationLink extends Model
{
    protected $guarded = ['id'];

    /** EMC's content never leaves through serialisation (the encrypted cast would decrypt it). */
    protected $hidden = ['remote_title', 'remote_url', 'remote_title_enc', 'remote_url_enc'];

    protected function casts(): array
    {
        return [
            'version' => 'integer', 'remote_due_at' => 'immutable_datetime', 'remote_due_all_day' => 'boolean',
            'closed_by_sync' => 'boolean', 'synced_at' => 'immutable_datetime', 'schema_seen' => 'integer',
            'remote_title_enc' => 'encrypted', 'remote_url_enc' => 'encrypted', 'remote_enc_ready' => 'boolean',
        ];
    }

    /** The title EMC sent last, from whichever columns hold it. */
    public function remoteTitle(): ?string
    {
        return $this->remote_enc_ready ? $this->remote_title_enc : $this->remote_title;
    }

    /** The ticket link EMC sent last, from whichever columns hold it. */
    public function remoteUrl(): ?string
    {
        return $this->remote_enc_ready ? $this->remote_url_enc : $this->remote_url;
    }

    /**
     * Record EMC's title and link encrypted, and clear the plain columns in the same write (null means "none", not "not moved yet").
     */
    public function setRemoteContent(?string $title, ?string $url): static
    {
        $this->forceFill(['remote_title_enc' => $title, 'remote_url_enc' => $url, 'remote_enc_ready' => true, 'remote_title' => null, 'remote_url' => null]);

        return $this;
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
