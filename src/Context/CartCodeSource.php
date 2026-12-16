<?php

namespace Ingenius\Influencers\Context;

/**
 * Fallback origin of the influencer code when the request has no X-Influencer-Code
 * header (DEC-003). S04 replaces the null implementation with influencer_cart_codes.
 */
interface CartCodeSource
{
    public function currentCode(): ?string;
}
