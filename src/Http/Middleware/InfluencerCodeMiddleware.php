<?php

namespace Ingenius\Influencers\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Ingenius\Influencers\Context\InfluencerContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Loads the X-Influencer-Code header into the request-scoped InfluencerContext
 * (DEC-003), together with the request scope (DEC-014): the code only counts on
 * the listing filtered by that same code, the product detail and the
 * cart/checkout/order routes. Only acts when the tenant has 'influencer-codes'.
 */
class InfluencerCodeMiddleware
{
    public const HEADER = 'X-Influencer-Code';

    public const DETAIL_URI = 'api/shop/products/{productible_id}';

    public const CART_PATHS = ['api/cart', 'api/cart/*', 'api/small-cart', 'api/orders', 'api/orders/*', 'api/checkout', 'api/checkout/*'];

    public function __construct(
        protected InfluencerContext $context
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Always reset, so a previous request's code is never reused.
        $this->context->setRequest(null, InfluencerContext::SCOPE_NONE);

        if (InfluencerContext::featureEnabled()) {
            $header = InfluencerContext::normalize($request->header(self::HEADER));
            $this->context->setRequest($header, $this->scopeOf($request, $header));
        }

        return $next($request);
    }

    protected function scopeOf(Request $request, ?string $header): string
    {
        if ($request->is('api/shop/products')) {
            $filter = InfluencerContext::normalize((string) $request->query('influencer', ''));

            return $header !== null && $filter === $header ? InfluencerContext::SCOPE_LISTING : InfluencerContext::SCOPE_NONE;
        }

        if ($request->route()?->uri() === self::DETAIL_URI) {
            return InfluencerContext::SCOPE_DETAIL;
        }

        if ($request->is(...self::CART_PATHS)) {
            return InfluencerContext::SCOPE_CART;
        }

        return InfluencerContext::SCOPE_NONE;
    }
}
