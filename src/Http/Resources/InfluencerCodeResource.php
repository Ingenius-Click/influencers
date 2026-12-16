<?php

namespace Ingenius\Influencers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Ingenius\Discounts\Models\DiscountCampaign;

class InfluencerCodeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'influencer_id' => $this->influencer_id,
            'code' => $this->code,
            'status' => $this->status,
            'campaign' => $this->whenLoaded('campaign', fn () => $this->campaign ? [
                'id' => $this->campaign->id,
                'name' => $this->campaign->name,
                'status' => self::campaignStatus($this->campaign),
            ] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * DEC-011: finished = end_date passed; paused = is_active false; otherwise active.
     */
    public static function campaignStatus(DiscountCampaign $campaign): string
    {
        if ($campaign->end_date && $campaign->end_date->isPast()) {
            return 'finished';
        }

        return $campaign->is_active ? 'active' : 'paused';
    }
}
