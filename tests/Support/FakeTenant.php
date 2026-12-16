<?php

namespace Ingenius\Influencers\Tests\Support;

/**
 * Minimal tenant for package tests: tenant()->hasFeature() answers from a fixed list.
 */
class FakeTenant
{
    /** products StockAvailabilityService builds cache keys with tenant()->id. */
    public string $id = 'test';

    public function __construct(public array $features = []) {}

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    public function hasFeatures(array $features): bool
    {
        return count(array_intersect($features, $this->features)) === count($features);
    }

    public function getTenantKey()
    {
        return $this->id;
    }
}
