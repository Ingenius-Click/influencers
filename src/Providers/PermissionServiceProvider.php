<?php

namespace Ingenius\Influencers\Providers;

use Illuminate\Support\ServiceProvider;
use Ingenius\Core\Support\PermissionsManager;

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
     * Register permissions.
     */
    protected function registerPermissions(PermissionsManager $permissionsManager): void
    {
        // Permissions are registered in later slices.
    }
}
