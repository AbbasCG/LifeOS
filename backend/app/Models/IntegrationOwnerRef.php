<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The stable, random identity of one LifeOS user's connection to one external account (EMC V2 contract, section 9.8). It lives apart from
 * webhook_endpoints, so rotating a secret or replacing an endpoint keeps it; it goes only with the user. Created by OwnerRefs::ensure().
 */
class IntegrationOwnerRef extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** Returned only by the signed Ping (PR-3), never through serialisation. */
    protected $hidden = ['owner_ref'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
