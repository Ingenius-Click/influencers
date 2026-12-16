<?php

namespace Ingenius\Influencers\Services;

final class EligibilityResult
{
    public const CAMPAIGN_EXPIRED = 'campaign_expired';
    public const CAMPAIGN_INACTIVE = 'campaign_inactive';
    public const CAMPAIGN_EXHAUSTED = 'campaign_exhausted';
    public const NOT_INFLUENCER_CAMPAIGN = 'not_influencer_campaign';
    public const CODE_INACTIVE = 'code_inactive';

    public function __construct(
        public readonly bool $ok,
        public readonly ?string $reason = null,
    ) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function fail(string $reason): self
    {
        return new self(false, $reason);
    }
}
