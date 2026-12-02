<?php

namespace App\Console\Commands;

use App\Integrations\Webhooks\WebhookEndpointService;
use App\Models\WebhookEndpoint;
use Illuminate\Console\Command;

/**
 * Secret rotation for a signed webhook endpoint (V2 contract 10.5). Without options: a new secret, printed once; the previous one keeps
 * verifying for integrations.webhooks.secret_overlap_hours (24) so the sender can switch without downtime. With --revoke-previous: no new
 * secret, the previous one stops verifying at once (after the sender's Ping answered "secret": "current"). owner_ref never changes.
 */
class RotateWebhookSecret extends Command
{
    protected $signature = 'lifeos:webhooks:rotate-secret
        {public_id : the endpoint\'s public id}
        {--revoke-previous : only stop the previous secret from verifying, now}
        {--force : skip the confirmation in production}';

    protected $description = 'Rotate a webhook endpoint\'s secret (printed once), or revoke its previous secret at once.';

    public function handle(WebhookEndpointService $endpoints): int
    {
        $endpoint = WebhookEndpoint::where('public_id', strtolower((string) $this->argument('public_id')))->first();
        if (! $endpoint) {
            $this->error('No webhook endpoint has that public id.');

            return self::FAILURE;
        }
        $what = $this->option('revoke-previous') ? 'revoke the previous secret of' : 'rotate the secret of';
        if (app()->isProduction() && ! $this->option('force') && ! $this->confirm("Really {$what} \"{$endpoint->name}\" ({$endpoint->provider_key})?")) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }
        if ($this->option('revoke-previous')) {
            $endpoints->revokePrevious($endpoint);
            $this->info('The previous secret no longer verifies.');

            return self::SUCCESS;
        }
        $secret = $endpoints->rotate($endpoint);
        $this->info('New secret for "'.$endpoint->name.'". The previous one keeps verifying for '.(int) config('integrations.webhooks.secret_overlap_hours', 24).' hours.');
        $this->line('Secret: '.$secret);
        $this->warn('The secret is shown only this once. Give it to the sender through a secure channel; it is stored encrypted and cannot be read back.');

        return self::SUCCESS;
    }
}
