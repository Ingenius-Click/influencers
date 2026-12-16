<?php

namespace Ingenius\Influencers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Ingenius\Discounts\Models\DiscountCampaign;

/** ENT-004: order attributed to an influencer code (REQ-006). */
class InfluencerOrderAttribution extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'influencer_id', 'influencer_code_id', 'code', 'campaign_id', 'units', 'discount_total_cents', 'is_manual',
    ];

    protected $casts = [
        'units' => 'integer',
        'discount_total_cents' => 'integer',
        'is_manual' => 'boolean',
    ];

    public function influencer(): BelongsTo
    {
        return $this->belongsTo(Influencer::class)->withTrashed();
    }

    public function influencerCode(): BelongsTo
    {
        return $this->belongsTo(InfluencerCode::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(DiscountCampaign::class, 'campaign_id');
    }
}
