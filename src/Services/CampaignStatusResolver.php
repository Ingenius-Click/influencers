<?php

namespace Ingenius\Influencers\Services;

use Ingenius\Discounts\Models\DiscountCampaign;

/**
 * Computed campaign status (DEC-011 + §10): deleted > finished > paused > scheduled > active.
 */
class CampaignStatusResolver
{
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const SCHEDULED = 'scheduled';
    public const FINISHED = 'finished';
    public const DELETED = 'deleted';

    public function status(DiscountCampaign $campaign): string
    {
        if ($campaign->trashed()) {
            return self::DELETED;
        }

        if ($campaign->end_date && $campaign->end_date->isPast()) {
            return self::FINISHED;
        }

        if (! $campaign->is_active) {
            return self::PAUSED;
        }

        if ($campaign->start_date && $campaign->start_date->isFuture()) {
            return self::SCHEDULED;
        }

        return self::ACTIVE;
    }
}
