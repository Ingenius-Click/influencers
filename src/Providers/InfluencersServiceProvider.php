<?php

namespace Ingenius\Influencers\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Models\InfluencerCode;
use Illuminate\Support\ServiceProvider;
use Ingenius\Core\Services\EventRegistryService;
use Ingenius\Core\Services\FeatureManager;
use Ingenius\Core\Support\TenantInitializationManager;
use Ingenius\Influencers\Console\Commands\EnableInfluencerNotificationsCommand;
use Ingenius\Influencers\Events\InfluencerCodeAssignedEvent;
use Ingenius\Influencers\Initializers\InfluencersTenantInitializer;
use Ingenius\Influencers\Notifications\Resolvers\InfluencerRecipientResolver;
use Ingenius\Core\Services\PackageHookManager;
use Ingenius\Core\Services\TenantMiddlewareManager;
use Ingenius\Core\Traits\RegistersConfigurations;
use Ingenius\Core\Traits\RegistersMigrations;
use Ingenius\Influencers\Context\CartCodeSource;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Extensions\InfluencerOrderExtension;
use Ingenius\Influencers\Features\InfluencerCodesFeature;
use Ingenius\Influencers\Features\InfluencerReportFeature;
use Ingenius\Influencers\Features\ManageInfluencersFeature;
use Ingenius\Influencers\Http\Middleware\InfluencerCodeMiddleware;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Policies\InfluencerPolicy;
use Ingenius\Influencers\Services\CartCodeStore;
use Ingenius\Influencers\Services\InfluencerProductService;
use Ingenius\Orders\Services\OrderExtensionManager;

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
            $manager->register(new InfluencerReportFeature());
        });

        // Request context (DEC-003): scoped = one instance per request/job, never shared (RISK-003).
        // The cart fallback is influencer_cart_codes (S04); only read in the cart scope (DEC-014).
        $this->app->scoped(CartCodeStore::class);
        $this->app->bind(CartCodeSource::class, fn ($app) => $app->make(CartCodeStore::class));
        $this->app->scoped(InfluencerContext::class);
        $this->app->scoped(InfluencerProductService::class);

        $this->app->afterResolving(TenantMiddlewareManager::class, function (TenantMiddlewareManager $manager) {
            $manager->register(InfluencerCodeMiddleware::class, 30);
        });

        // Order attribution (REQ-006) and influencer_warning (REQ-008); runs after discounts (10).
        $this->app->afterResolving(OrderExtensionManager::class, function (OrderExtensionManager $manager) {
            $manager->register($this->app->make(InfluencerOrderExtension::class));
        });

        // REQ-010: influencer.code_assigned notification (mirrors orders OrdersServiceProvider).
        $this->app->afterResolving(EventRegistryService::class, function (EventRegistryService $registry) {
            $registry->register(
                eventClass: InfluencerCodeAssignedEvent::class,
                key: InfluencerCodeAssignedEvent::KEY,
                label: __('influencers::messages.email.code_assigned_label'),
                // core renders core::emails.templates.{customer|admin}.{viewName}; resources/core-views
                // provides that path and includes influencers::emails.code-assigned.
                viewName: 'influencer-code-assigned',
                recipientResolver: InfluencerRecipientResolver::class,
                notifiable: true,
                description: __('influencers::messages.email.code_assigned_description'),
                package: 'influencers',
                defaultChannels: ['email']
            );
        });

        // DEC-016: new tenants get the code email enabled (mirrors CoinsServiceProvider).
        $this->app->afterResolving(TenantInitializationManager::class, function (TenantInitializationManager $manager) {
            $manager->register($this->app->make(InfluencersTenantInitializer::class));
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

            // After shopcart's cart merge (10): the guest cart code moves to the user.
            $manager->register('auth.login', function ($data, $context = []) {
                if (InfluencerContext::featureEnabled()) {
                    $this->app->make(CartCodeStore::class)->moveGuestToUser(
                        $context['guest_token'] ?? null,
                        $context['user_id'] ?? null,
                        $context['user_class'] ?? null,
                    );
                }

                return $data;
            }, 20);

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

        // Borrado lógico de una campaña: sus códigos dejan de dar precio y se vacían los carritos
        // que la usaban. Atribuciones y códigos se conservan para el historial.
        DiscountCampaign::deleted(function (DiscountCampaign $campaign) {
            if ($campaign->isForceDeleting()) {
                return;
            }
            InfluencerCode::where('campaign_id', $campaign->id)->update(['status' => 'inactive']);
            DB::table('influencer_cart_codes')->where('campaign_id', $campaign->id)->delete();
        });

        // Load views
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'influencers');
        // Extra path in core's namespace for core::emails.templates.customer.influencer-code-assigned.
        $this->loadViewsFrom(__DIR__.'/../../resources/core-views', 'core');

        if ($this->app->runningInConsole()) {
            $this->commands([EnableInfluencerNotificationsCommand::class]);
        }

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
