<?php

namespace Ingenius\Influencers\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Response;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Services\CampaignEligibilityService;

/**
 * Public resolve (CONTRATOS §1, REQ-003). Any invalid case answers the same neutral
 * 404, so it never reveals that a code exists but its campaign is not live.
 */
class ShopInfluencerCodeController extends Controller
{
    public function show(string $code, CampaignEligibilityService $eligibility): JsonResponse
    {
        $model = InfluencerCode::query()
            ->with(['campaign', 'influencer'])
            ->where('code', InfluencerContext::normalize($code))
            ->first();

        if (! $model || ! $eligibility->checkCode($model)->ok) {
            return Response::api(message: __('influencers::messages.code.not_found'), code: 404);
        }

        return Response::api(message: __('influencers::messages.code_resolved'), data: [
            'code' => $model->code,
            'campaign' => [
                'id' => $model->campaign->id,
                'name' => $model->campaign->name,
                'end_date' => $model->campaign->end_date?->toIso8601String(),
            ],
            'influencer' => [
                'alias' => $model->influencer->alias,
            ],
        ]);
    }
}
