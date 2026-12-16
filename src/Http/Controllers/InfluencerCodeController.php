<?php

namespace Ingenius\Influencers\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Response;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Core\Http\Controllers\Controller;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Http\Requests\InfluencerCodeRequest;
use Ingenius\Influencers\Http\Requests\SuggestCodeRequest;
use Ingenius\Influencers\Http\Resources\InfluencerCodeResource;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Services\CodeGenerator;

class InfluencerCodeController extends Controller
{
    use AuthorizesRequests;

    public function store(InfluencerCodeRequest $request, Influencer $influencer): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'update', $influencer);

        $code = $influencer->codes()->create($request->validated());

        return Response::api(
            message: __('influencers::messages.code_created'),
            data: new InfluencerCodeResource($code->load('campaign')),
            code: 201,
        );
    }

    public function update(InfluencerCodeRequest $request, Influencer $influencer, InfluencerCode $code): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'update', $influencer);
        abort_unless($code->influencer_id === $influencer->id, 404);

        $code->update($request->validated());

        return Response::api(
            message: __('influencers::messages.code_updated'),
            data: new InfluencerCodeResource($code->load('campaign')),
        );
    }

    public function destroy(Influencer $influencer, InfluencerCode $code): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'update', $influencer);
        abort_unless($code->influencer_id === $influencer->id, 404);

        // Codes with attributions cannot be deleted: enforced in S04.
        $code->delete();

        return Response::api(message: __('influencers::messages.code_deleted'));
    }

    public function suggest(SuggestCodeRequest $request, CodeGenerator $generator): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'create', Influencer::class);

        $campaign = DiscountCampaign::findOrFail($request->validated('campaign_id'));

        return Response::api(
            message: __('influencers::messages.code_suggested'),
            data: ['code' => $generator->suggest($request->validated('alias'), $campaign)],
        );
    }
}
