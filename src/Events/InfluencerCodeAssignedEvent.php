<?php

namespace Ingenius\Influencers\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Ingenius\Influencers\Models\InfluencerCode;

/** REQ-010: an influencer code is sent to its influencer (core notification key influencer.code_assigned). */
class InfluencerCodeAssignedEvent
{
    use Dispatchable, SerializesModels;

    public const KEY = 'influencer.code_assigned';

    public function __construct(public InfluencerCode $code) {}

    public function getCode(): InfluencerCode
    {
        return $this->code;
    }
}
