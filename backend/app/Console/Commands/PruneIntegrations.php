<?php

namespace App\Console\Commands;

use App\Integrations\OAuth\OAuthStateStore;
use App\Integrations\Sync\SyncRunPruner;
use App\Integrations\Webhooks\WebhookEndpointService;
use Illuminate\Console\Command;

class PruneIntegrations extends Command
{
    protected $signature = 'lifeos:integrations:prune';

    protected $description = 'Delete expired OAuth states, old webhook deliveries (including their stored payloads) and old sync runs; empty old failed payloads where a provider\'s retention says so.';

    public function handle(OAuthStateStore $states, WebhookEndpointService $webhooks, SyncRunPruner $runs): int
    {
        $this->info(sprintf('Removed %d OAuth state(s), %d webhook delivery record(s) and %d old sync run(s); emptied %d failed delivery payload(s).',
            $states->prune(), $webhooks->prune(), $runs->prune(), $webhooks->purgeFailedPayloads()));

        return self::SUCCESS;
    }
}
