<?php

use Illuminate\Support\Facades\Route;
use Ingenius\Influencers\Http\Controllers\InfluencerCodeController;
use Ingenius\Influencers\Http\Controllers\InfluencerController;
use Ingenius\Influencers\Http\Controllers\InfluencerReportController;
use Ingenius\Influencers\Http\Controllers\ShopInfluencerCodeController;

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
        // Report (REQ-007), declared before the resource so "report" is not taken as an {influencer} id.
        Route::prefix('influencers')
            ->middleware('tenant.has.feature:influencer-report')
            ->group(function () {
                Route::get('report', [InfluencerReportController::class, 'index']);
                Route::get('report/export', [InfluencerReportController::class, 'export']);
            });

        // Manual invoice selector (REQ-009): gated by influencer-codes, not manage-influencers (README §10).
        Route::get('influencers/codes/actives', [InfluencerCodeController::class, 'actives'])
            ->middleware('tenant.has.feature:influencer-codes');

        Route::prefix('influencers')
            ->middleware('tenant.has.feature:manage-influencers')
            ->group(function () {
                // Declared before the resource so "codes" is not taken as an {influencer} id.
                Route::get('codes/suggest', [InfluencerCodeController::class, 'suggest']);
                Route::post('codes/{code}/send', [InfluencerCodeController::class, 'send']);

                Route::post('{influencer}/codes', [InfluencerCodeController::class, 'store']);
                Route::put('{influencer}/codes/{code}', [InfluencerCodeController::class, 'update']);
                Route::delete('{influencer}/codes/{code}', [InfluencerCodeController::class, 'destroy']);
            });

        Route::apiResource('influencers', InfluencerController::class)
            ->middleware('tenant.has.feature:manage-influencers');
    });

// Public resolve (CONTRATOS §1): neutral 404 for any invalid code.
Route::middleware(['api', 'throttle:10,1', 'tenant.has.feature:influencer-codes'])
    ->prefix('api/shop')
    ->group(function () {
        Route::get('influencer-codes/{code}', [ShopInfluencerCodeController::class, 'show']);
    });
