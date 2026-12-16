<?php

use Illuminate\Support\Facades\Route;
use Ingenius\Influencers\Http\Controllers\InfluencerCodeController;
use Ingenius\Influencers\Http\Controllers\InfluencerController;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here is where you can register tenant-specific routes for your package.
| These routes are loaded by the RouteServiceProvider within a group which
| contains the tenant middleware for multi-tenancy support.
|
*/

Route::middleware(['api', 'tenant.user'])
    ->prefix('api')->group(function () {
        Route::prefix('influencers')
            ->middleware('tenant.has.feature:manage-influencers')
            ->group(function () {
                // Declared before the resource so "codes" is not taken as an {influencer} id.
                Route::get('codes/suggest', [InfluencerCodeController::class, 'suggest']);

                Route::post('{influencer}/codes', [InfluencerCodeController::class, 'store']);
                Route::put('{influencer}/codes/{code}', [InfluencerCodeController::class, 'update']);
                Route::patch('{influencer}/codes/{code}', [InfluencerCodeController::class, 'update']);
                Route::delete('{influencer}/codes/{code}', [InfluencerCodeController::class, 'destroy']);
            });

        Route::apiResource('influencers', InfluencerController::class)
            ->middleware('tenant.has.feature:manage-influencers');
    });
