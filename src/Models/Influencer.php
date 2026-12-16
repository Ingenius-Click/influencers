<?php

namespace Ingenius\Influencers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Influencer extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = ['name', 'alias', 'social_network', 'email', 'status'];

    public function codes(): HasMany
    {
        return $this->hasMany(InfluencerCode::class);
    }
}
