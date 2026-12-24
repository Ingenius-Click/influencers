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
        'order_id', 'influencer_id', 'influencer_alias', 'influencer_code_id', 'code', 'campaign_id', 'campaign_name', 'units', 'discount_total_cents', 'is_manual',
    ];

    protected $casts = [
        'units' => 'integer',
        'discount_total_cents' => 'integer',
        'is_manual' => 'boolean',
    ];

    /** Copia campaign_name e influencer_alias al crear: el historial no depende de la campaña viva. */
    protected static function booted(): void
    {
        static::creating(function (self $attribution) {
            $attribution->campaign_name ??= DiscountCampaign::withTrashed()->whereKey($attribution->campaign_id)->value('name');
            $attribution->influencer_alias ??= Influencer::withTrashed()->whereKey($attribution->influencer_id)->value('alias');
        });
    }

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
        // Incluye campañas eliminadas (borrado lógico): es historial.
        return $this->belongsTo(DiscountCampaign::class, 'campaign_id')->withTrashed();
    }
}
