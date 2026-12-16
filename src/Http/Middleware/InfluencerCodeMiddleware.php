<?php

namespace Ingenius\Influencers\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Ingenius\Influencers\Context\InfluencerContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Loads the X-Influencer-Code header (upper-cased) into the request-scoped
 * InfluencerContext (DEC-003). Only acts when the tenant has 'influencer-codes'.
 */
class InfluencerCodeMiddleware
{
    public const HEADER = 'X-Influencer-Code';

    public function __construct(
        protected InfluencerContext $context
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Always reset, so a previous request's code is never reused.
        $this->context->setHeaderCode(null);

        if (InfluencerContext::featureEnabled() && $request->hasHeader(self::HEADER)) {
            $this->context->setHeaderCode(strtoupper(trim((string) $request->header(self::HEADER))));
        }

        return $next($request);
    }
}
