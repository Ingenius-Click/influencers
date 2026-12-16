<?php

namespace Ingenius\Influencers\Tests;

use Illuminate\Support\Facades\DB;
use Ingenius\Core\Http\Middleware\InitializeTenancyByRequestData;
use Ingenius\Core\Providers\MacrosServiceProvider;
use Ingenius\Core\Services\PackageHookManager;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Discounts\Providers\DiscountsServiceProvider;
use Ingenius\Influencers\Providers\InfluencersServiceProvider;
use Ingenius\Influencers\Tests\Support\PassThroughMiddleware;
use Ingenius\Influencers\Tests\Support\TestUser;
use Orchestra\Testbench\TestCase as BaseTestCase;

/**
 * Package tests run without tenancy (S01 lesson, discounts/tests/TestCase.php):
 * - tenant migrations of discounts, products and influencers are run directly with artisan migrate;
 * - tenancy/feature/user middleware are replaced by a pass-through (feature gating is core's job);
 * - authorization uses TestUser (config core.tenant_user_model) with an explicit permission list.
 */
class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app)
    {
        return [
            MacrosServiceProvider::class,
            DiscountsServiceProvider::class,
            InfluencersServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testbench');
        $app['config']->set('database.connections.testbench', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);

        // AuthHelper resolves the sanctum guard; sanctum is not installed in package tests.
        $app['config']->set('auth.guards.sanctum', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('core.tenant_user_model', TestUser::class);

        // Same singleton binding as core's CoreServiceProvider (not loaded here).
        $app->singleton(PackageHookManager::class, fn () => new PackageHookManager());

        $app['router']->aliasMiddleware('tenant.user', PassThroughMiddleware::class);
        $app['router']->aliasMiddleware('tenant.has.feature', PassThroughMiddleware::class);
        $app->bind(InitializeTenancyByRequestData::class, PassThroughMiddleware::class);
    }

    protected function defineDatabaseMigrations()
    {
        // Only the core settings table (products' product_settings migration writes to it).
        foreach ([
            __DIR__ . '/../../core/database/migrations/tenant/2025_07_08_000000_create_settings_table.php',
            __DIR__ . '/../../discounts/database/migrations/tenant',
            __DIR__ . '/../../products/database/migrations/tenant',
            __DIR__ . '/../database/migrations/tenant',
        ] as $path) {
            if (! file_exists($path)) {
                continue;
            }
            $this->artisan('migrate', ['--path' => realpath($path), '--realpath' => true])->run();
        }
    }

    protected function makeCampaign(array $attrs = []): DiscountCampaign
    {
        return DiscountCampaign::create(array_merge([
            'name' => 'Navidad',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
            'is_active' => true,
            'priority' => 10,
            'is_stackable' => false,
            'requires_influencer_code' => true,
        ], $attrs));
    }

    protected function insertProduct(string $name, string $sku): int
    {
        return DB::table('products')->insertGetId([
            'name' => $name, 'sku' => $sku, 'regular_price' => 100, 'sale_price' => 100,
            'short_description' => 'x', 'slug' => strtolower($sku) . uniqid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
