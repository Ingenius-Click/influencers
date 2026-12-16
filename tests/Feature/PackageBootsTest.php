<?php

namespace Ingenius\Influencers\Tests\Feature;

use Ingenius\Influencers\Providers\InfluencersServiceProvider;
use Ingenius\Influencers\Tests\TestCase;

class PackageBootsTest extends TestCase
{
    public function test_service_provider_is_loaded(): void
    {
        $this->assertNotNull($this->app->getProvider(InfluencersServiceProvider::class));
    }

    public function test_influencers_config_exists(): void
    {
        $this->assertTrue($this->app['config']->has('influencers'));
    }
}
