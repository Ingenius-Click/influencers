<?php

namespace Ingenius\Influencers\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Ingenius\Core\Services\FeatureManager;
use Ingenius\Core\Traits\RegistersConfigurations;
use Ingenius\Core\Traits\RegistersMigrations;
use Ingenius\Influencers\Features\ManageInfluencersFeature;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Policies\InfluencerPolicy;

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
