<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * REQ-003 (README §10): invalid influencer codes per tenant + IP, shared by the
 * X-Influencer-Code header (InfluencerCodeMiddleware) and the public resolve, with the
 * resolve's threshold (10 per minute). Valid codes never consume it.
 */
class InvalidCodeLimiter
{
    public const MAX_ATTEMPTS = 10;
    public const DECAY_SECONDS = 60;

    public function key(Request $request): string
    {
        return 'influencer-code-invalid:' . (tenant()?->getTenantKey() ?? 'central') . '|' . $request->ip();
    }

    public function tooManyAttempts(Request $request): bool
    {
        return RateLimiter::tooManyAttempts($this->key($request), self::MAX_ATTEMPTS);
    }

    public function hit(Request $request): void
    {
        RateLimiter::hit($this->key($request), self::DECAY_SECONDS);
    }
}
