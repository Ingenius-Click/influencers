<?php

namespace Ingenius\Influencers\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Services\CartCodeStore;
use Ingenius\Influencers\Services\InvalidCodeLimiter;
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

    /** Product detail and its variations (they carry prices); attributes do not. */
    public const DETAIL_PATTERN = '#^api/shop/products/[^/]+(/variations)?$#';

    /** Purchase routes only (shopcart and orders routes/tenant.php); admin order routes excluded. */
    public const CART_PATHS = ['api/cart', 'api/cart/*', 'api/small-cart', 'api/checkout/*'];

    public function __construct(
        protected InfluencerContext $context,
        protected CartCodeStore $cartCodes,
        protected InvalidCodeLimiter $limiter,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Always reset, so a previous request's code is never reused.
        $this->context->setRequest(null, InfluencerContext::SCOPE_NONE);

        if (InfluencerContext::featureEnabled()) {
            $header = InfluencerContext::normalize($request->header(self::HEADER));

            // Over the invalid-code limit (REQ-003): the header is ignored before it is
            // evaluated, so codes cannot keep being tried. The cart's own code still applies.
            if ($header !== null && $this->limiter->tooManyAttempts($request)) {
                $header = null;
            }

            $scope = $this->scopeOf($request, $header);
            $this->context->setRequest($header, $scope);

            // Only headers the context evaluates (scope != none) can be counted as invalid.
            if ($header !== null && $scope !== InfluencerContext::SCOPE_NONE && $this->context->codeModel() === null) {
                $this->limiter->hit($request);
            }

            // Cart requests (add, update, view) with a valid header remember the code for the
            // cart (S04), so later cart/checkout/order requests work without the header.
            if ($header !== null && $scope === InfluencerContext::SCOPE_CART && ! $request->is('api/orders')) {
                $code = $this->context->codeModel();

                if ($code !== null) {
                    $this->cartCodes->remember($code);
                }
            }
        }

        return $next($request);
    }

    protected function scopeOf(Request $request, ?string $header): string
    {
        if ($request->is('api/shop/products')) {
            $filter = InfluencerContext::normalize((string) $request->query('influencer', ''));

            return $header !== null && $filter === $header ? InfluencerContext::SCOPE_LISTING : InfluencerContext::SCOPE_NONE;
        }

        if (preg_match(self::DETAIL_PATTERN, $request->path())) {
            return InfluencerContext::SCOPE_DETAIL;
        }

        // POST api/orders = create the order (checkout).
        if ($request->is(...self::CART_PATHS) || ($request->isMethod('POST') && $request->is('api/orders'))) {
            return InfluencerContext::SCOPE_CART;
        }

        return InfluencerContext::SCOPE_NONE;
    }
}
