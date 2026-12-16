<?php

namespace Ingenius\Influencers\Features;

use Ingenius\Core\Interfaces\FeatureInterface;

class InfluencerCodesFeature implements FeatureInterface
{
    public function getIdentifier(): string
    {
        return 'influencer-codes';
    }

    public function getName(): string
    {
        return __('Influencer codes');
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
