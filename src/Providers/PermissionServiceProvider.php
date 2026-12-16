<?php

namespace Ingenius\Influencers\Providers;

use Illuminate\Support\ServiceProvider;
use Ingenius\Core\Support\PermissionsManager;
use Ingenius\Influencers\Policies\InfluencerPolicy;

class PermissionServiceProvider extends ServiceProvider
{
    protected string $packageName = 'Influencers';

    /**
     * Bootstrap services.
     */
    public function boot(PermissionsManager $permissionsManager): void
    {
        $this->registerPermissions($permissionsManager);
    }

    /**
     * Register permissions (CONTRATOS §4).
     */
    protected function registerPermissions(PermissionsManager $permissionsManager): void
    {
        $permissions = [
            InfluencerPolicy::VIEW => ['View influencers', 'view_influencers'],
            InfluencerPolicy::CREATE => ['Create influencers', 'create_influencers'],
            InfluencerPolicy::EDIT => ['Edit influencers', 'edit_influencers'],
            InfluencerPolicy::DELETE => ['Delete influencers', 'delete_influencers'],
            InfluencerPolicy::REPORT_VIEW => ['View influencer report', 'view_influencer_report'],
            InfluencerPolicy::CODES_SEND => ['Send codes to influencers', 'send_influencer_codes'],
        ];

        foreach ($permissions as $name => [$description, $key]) {
            $permissionsManager->register(
                $name,
                $description,
                $this->packageName,
                'tenant',
                __("influencers::permissions.display_names.{$key}"),
                __('influencers::permissions.groups.influencers')
            );
        }
    }
}
