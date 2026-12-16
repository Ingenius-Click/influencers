<?php

namespace Ingenius\Influencers\Console\Commands;

use Illuminate\Console\Command;
use Ingenius\Core\Models\Tenant;
use Ingenius\Influencers\Initializers\InfluencersTenantInitializer;

/** DEC-016: enables the influencer.code_assigned email for existing tenants (e.g. zonakliente). */
class EnableInfluencerNotificationsCommand extends Command
{
    protected $signature = 'influencers:enable-notifications {tenant? : Tenant ID (all tenants when omitted)}';

    protected $description = 'Create the enabled influencer.code_assigned email configuration for existing tenants';

    public function handle(InfluencersTenantInitializer $initializer): int
    {
        $tenantId = $this->argument('tenant');
        $tenants = $tenantId ? Tenant::query()->whereKey($tenantId)->get() : Tenant::all();

        if ($tenantId && $tenants->isEmpty()) {
            $this->error("Tenant with ID '{$tenantId}' not found.");

            return self::FAILURE;
        }

        foreach ($tenants as $tenant) {
            $tenant->run(fn () => $initializer->enableNotifications());
            $this->info("Influencer notifications enabled for tenant '{$tenant->getTenantKey()}'");
        }

        return self::SUCCESS;
    }
}
