<?php

namespace Ingenius\Influencers\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Ingenius\Core\Services\FeatureManager;
use Ingenius\Core\Services\PackageHookManager;
use Ingenius\Core\Services\TenantMiddlewareManager;
use Ingenius\Core\Traits\RegistersConfigurations;
use Ingenius\Core\Traits\RegistersMigrations;
use Ingenius\Influencers\Context\CartCodeSource;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Context\NullCartCodeSource;
use Ingenius\Influencers\Features\InfluencerCodesFeature;
use Ingenius\Influencers\Features\ManageInfluencersFeature;
use Ingenius\Influencers\Http\Middleware\InfluencerCodeMiddleware;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Policies\InfluencerPolicy;
use Ingenius\Influencers\Services\InfluencerProductService;

class InfluencersServiceProvider extends ServiceProvider
{
    use RegistersMigrations, RegistersConfigurations;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/influencers.php', 'influencers');

        // Load translations early so they're available for permission registration
        $this->loadTranslationsFrom(__DIR__.'/../../lang', 'influencers');

        // Register the route service provider
        $this->app->register(RouteServiceProvider::class);

        // Register the permission service provider
        $this->app->register(PermissionServiceProvider::class);

        // Register features
        $this->app->afterResolving(FeatureManager::class, function (FeatureManager $manager) {
            $manager->register(new ManageInfluencersFeature());
            $manager->register(new InfluencerCodesFeature());
        });

        // Request context (DEC-003): scoped = one instance per request/job, never shared (RISK-003).
        // S04 replaces the null cart source with influencer_cart_codes.
        $this->app->bindIf(CartCodeSource::class, NullCartCodeSource::class);
        $this->app->scoped(InfluencerContext::class);
        $this->app->scoped(InfluencerProductService::class);

        $this->app->afterResolving(TenantMiddlewareManager::class, function (TenantMiddlewareManager $manager) {
            $manager->register(InfluencerCodeMiddleware::class, 30);
        });

        $this->registerHooks();
    }

    /**
     * Hooks of CONTRATOS §2. Handlers resolve the scoped services on every call.
     */
    protected function registerHooks(): void
    {
        $this->app->afterResolving(PackageHookManager::class, function (PackageHookManager $manager) {
            $manager->register(
                'discounts.influencer.allowed_campaign_ids',
                fn (array $ids) => array_values(array_unique([...$ids, ...$this->app->make(InfluencerContext::class)->allowedCampaignIds()])),
                10
            );

            $manager->register(
                'products.query.influencer',
                fn ($query, $context = []) => $this->app->make(InfluencerProductService::class)->filterQuery($query, $context),
                10
            );

            $manager->register(
                'product.array.extend',
                fn (array $data, $context = []) => $this->app->make(InfluencerProductService::class)->extendProductArray($data, $context),
                20
            );

            $manager->register(
                'product.price_cache.context_key',
                fn ($suffix) => $this->app->make(InfluencerProductService::class)->priceCacheSuffix((string) $suffix),
                10
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register configuration with the registry
        $this->registerConfig(__DIR__.'/../../config/influencers.php', 'influencers', 'influencers');

        // Register migrations with the registry
        $this->registerMigrations(__DIR__.'/../../database/migrations', 'influencers');

        // Check if there's a tenant migrations directory and register it
        $tenantMigrationsPath = __DIR__.'/../../database/migrations/tenant';
        if (is_dir($tenantMigrationsPath)) {
            $this->registerTenantMigrations($tenantMigrationsPath, 'influencers');
        }

        Gate::policy(Influencer::class, InfluencerPolicy::class);

        // Load views
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'influencers');

        // Load migrations
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        // Publish configuration
        $this->publishes([
            __DIR__.'/../../config/influencers.php' => config_path('influencers.php'),
        ], 'influencers-config');

        // Publish translations
        $this->publishes([
            __DIR__.'/../../lang' => $this->app->langPath('vendor/influencers'),
        ], 'influencers-lang');
    }
}
