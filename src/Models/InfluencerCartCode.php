<?php

namespace Ingenius\Influencers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ENT-003: influencer code remembered for a cart (user or guest_token). */
class InfluencerCartCode extends Model
{
    protected $fillable = ['owner_type', 'owner_id', 'guest_token', 'influencer_code_id', 'campaign_id', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];

    public function influencerCode(): BelongsTo
    {
        return $this->belongsTo(InfluencerCode::class);
    }
}
