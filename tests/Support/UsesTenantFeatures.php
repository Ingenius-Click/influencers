<?php

namespace Ingenius\Influencers\Tests\Support;

use Stancl\Tenancy\Contracts\Tenant;
use Stancl\Tenancy\Tenancy;

trait UsesTenantFeatures
{
    /** Makes tenant() return a FakeTenant with these features (both tenant() helpers). */
    protected function withTenantFeatures(array $features): void
    {
        $tenant = new FakeTenant($features);
        $this->app->instance(Tenant::class, $tenant);
        $this->app->make(Tenancy::class)->tenant = $tenant;
    }
}
