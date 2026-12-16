<?php

namespace Ingenius\Influencers\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Ingenius\Discounts\Models\DiscountCampaign;

class InfluencerCode extends Model
{
    protected $fillable = ['influencer_id', 'campaign_id', 'code', 'status'];

    protected $attributes = ['status' => 'active'];

    protected function code(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : strtoupper(trim($value)));
    }

    public function influencer(): BelongsTo
    {
        return $this->belongsTo(Influencer::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(DiscountCampaign::class, 'campaign_id');
    }
}
