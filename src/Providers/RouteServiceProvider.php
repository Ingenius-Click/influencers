<?php

namespace Ingenius\Influencers\Providers;

use Ingenius\Core\Http\Middleware\InitializeTenancyByRequestData;
use Ingenius\Core\Services\TenantMiddlewareManager;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'Influencers';

    /**
     * Called before routes are registered.
     *
     * Register any model bindings or pattern based filters.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * Define the routes for the application.
     */
    public function map(): void
    {
        // Only tenant routes: the package has no central api/web routes.
        $this->mapTenantRoutes();
    }

    /**
     * Define the "tenant" routes for the application.
     *
     * These routes all receive tenant specific middleware.
     */
    protected function mapTenantRoutes(): void
    {
        $routeFile = __DIR__.'/../../routes/tenant.php';

        if (file_exists($routeFile)) {
            Route::middleware([
                InitializeTenancyByRequestData::class,
                ...TenantMiddlewareManager::all(),
            ])->group(function () use ($routeFile) {
                require $routeFile;
            });
        }
    }
}
