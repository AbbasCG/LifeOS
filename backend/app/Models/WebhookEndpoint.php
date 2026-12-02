<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A receiving address for signed inbound webhooks. Its secret is shown once at creation and stored encrypted.
 */
class WebhookEndpoint extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret', 'previous_secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted', 'previous_secret' => 'encrypted', 'enabled' => 'boolean', 'require_event_id' => 'boolean',
            'previous_secret_expires_at' => 'immutable_datetime', 'last_delivery_at' => 'immutable_datetime',
            'min_signature_version' => 'integer', 'min_schema_version' => 'integer',
        ];
    }

    /**
     * An EMC endpoint on the V2 contract: signature v2, canonical paths, Ping and the Delivery Status API, 409 for a reused event id, 64 KB,
     * 30-day retention. Every other endpoint (V1 EMC, n8n, generic) keeps the V1 rules unchanged.
     */
    public function isEmcV2(): bool
    {
        return $this->provider_key === 'emc' && (int) $this->min_schema_version >= 2;
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
