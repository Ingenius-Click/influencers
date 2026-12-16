<?php

namespace Ingenius\Influencers\Services;

use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;

/**
 * Single place that decides whether an influencer campaign/code gives the exclusive
 * price (RULE-008, RULE-010). Campaign status comes from CampaignStatusResolver.
 */
class CampaignEligibilityService
{
    public function __construct(protected CampaignStatusResolver $statusResolver) {}

    /**
     * $units is accepted for the contract (CONTRATOS §4); exceeding max_units_per_order
     * never makes a campaign ineligible (P1: only N units get the price, handled in S04).
     */
    public function check(DiscountCampaign $campaign, ?int $units = null): EligibilityResult
    {
        if (! $campaign->requires_influencer_code) {
            return EligibilityResult::fail(EligibilityResult::NOT_INFLUENCER_CAMPAIGN);
        }

        $status = $this->statusResolver->status($campaign);

        if ($status === CampaignStatusResolver::FINISHED) {
            return EligibilityResult::fail(EligibilityResult::CAMPAIGN_EXPIRED);
        }

        if ($status !== CampaignStatusResolver::ACTIVE) {
            return EligibilityResult::fail(EligibilityResult::CAMPAIGN_INACTIVE);
        }

        if ($campaign->hasReachedLimit()) {
            return EligibilityResult::fail(EligibilityResult::CAMPAIGN_EXHAUSTED);
        }

        return EligibilityResult::ok();
    }

    /** Code-level checks (active code, influencer not deleted) plus check() on its campaign. */
    public function checkCode(InfluencerCode $code, ?int $units = null): EligibilityResult
    {
        if ($code->status !== 'active' || ! $code->influencer || $code->influencer->trashed()) {
            return EligibilityResult::fail(EligibilityResult::CODE_INACTIVE);
        }

        if (! $code->campaign) {
            return EligibilityResult::fail(EligibilityResult::CAMPAIGN_INACTIVE);
        }

        return $this->check($code->campaign, $units);
    }
}
