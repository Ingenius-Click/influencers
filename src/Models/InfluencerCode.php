<?php

namespace Ingenius\Influencers\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Context\InfluencerContext;

class InfluencerCode extends Model
{
    protected $fillable = ['influencer_id', 'campaign_id', 'code', 'status'];

    protected $attributes = ['status' => 'active'];

    protected function code(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : InfluencerContext::normalize($value));
    }

    public function influencer(): BelongsTo
    {
        return $this->belongsTo(Influencer::class);
    }

    public function campaign(): BelongsTo
    {
        // Incluye campañas eliminadas para mostrar el código en el historial; la elegibilidad
        // las rechaza por su estado (CampaignStatusResolver::DELETED).
        return $this->belongsTo(DiscountCampaign::class, 'campaign_id')->withTrashed();
    }
}
