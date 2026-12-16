<?php

namespace Ingenius\Influencers\Features;

use Ingenius\Core\Interfaces\FeatureInterface;

class InfluencerReportFeature implements FeatureInterface
{
    public function getIdentifier(): string
    {
        return 'influencer-report';
    }

    public function getName(): string
    {
        return __('influencers::messages.features.influencer_report');
    }

    public function getGroup(): string
    {
        return __('Influencers');
    }

    public function getPackage(): string
    {
        return 'influencers';
    }

    public function isBasic(): bool
    {
        return false;
    }
}
