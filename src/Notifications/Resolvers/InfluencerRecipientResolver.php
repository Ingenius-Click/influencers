<?php

namespace Ingenius\Influencers\Notifications\Resolvers;

use Ingenius\Core\Interfaces\RecipientResolverInterface;
use Ingenius\Core\Support\Recipient;
use Ingenius\Influencers\Models\InfluencerCode;

/** REQ-010: the influencer of the code is the (customer-type) recipient. Mirrors orders OrderRecipientResolver. */
class InfluencerRecipientResolver implements RecipientResolverInterface
{
    /** @return array<Recipient> */
    public function resolve($event): array
    {
        $code = $this->extractCode($event);
        $influencer = $code?->influencer;

        if (! $influencer || empty($influencer->email)) {
            return [];
        }

        return [new Recipient(name: $influencer->name, email: $influencer->email, isCustomer: true)];
    }

    public function getNotificationData($event): array
    {
        $code = $this->extractCode($event);

        if (! $code) {
            return [];
        }

        $campaign = $code->campaign;

        return [
            'influencer' => (object) [
                'name' => $code->influencer?->name,
                'alias' => $code->influencer?->alias,
                'email' => $code->influencer?->email,
            ],
            'code' => (object) [
                'id' => $code->id,
                'code' => $code->code,
            ],
            'campaign' => (object) [
                'id' => $campaign?->id,
                'name' => $campaign?->name,
                'end_date' => $campaign?->end_date,
                'end_date_formatted' => $campaign?->end_date?->format('d/m/Y'),
            ],
            // Flat scalars for the editable template subject/slots variables.
            'code_value' => $code->code,
            'campaign_name' => $campaign?->name,
            'influencer_name' => $code->influencer?->name,
            'event_type' => 'influencer_code_assigned',
        ];
    }

    protected function extractCode(object $event): ?InfluencerCode
    {
        if (! method_exists($event, 'getCode')) {
            return null;
        }

        $code = $event->getCode();

        if (! $code instanceof InfluencerCode) {
            return null;
        }

        return $code->loadMissing(['influencer', 'campaign']);
    }
}
