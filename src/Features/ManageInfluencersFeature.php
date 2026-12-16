<?php

namespace Ingenius\Influencers\Features;

use Ingenius\Core\Interfaces\FeatureInterface;

class ManageInfluencersFeature implements FeatureInterface
{
    public function getIdentifier(): string
    {
        return 'manage-influencers';
    }

    public function getName(): string
    {
        return __('Manage influencers');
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
