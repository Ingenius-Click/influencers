<?php

namespace Ingenius\Influencers\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\ValidationException;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Core\Http\Controllers\Controller;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Http\Requests\StoreInfluencerRequest;
use Ingenius\Influencers\Http\Resources\InfluencerResource;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Services\CodeGenerator;

class InfluencerController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'viewAny', Influencer::class);

        $influencers = Influencer::query()
            ->with('codes.campaign')
            // LOWER(col) LIKE LOWER(?): case-insensitive on every driver (PostgreSQL's LIKE is not).
            ->when($request->query('search'), fn ($q, $search) => $q->where(function ($q) use ($search) {
                $grammar = $q->getQuery()->getGrammar();
                $q->whereRaw('LOWER(' . $grammar->wrap('name') . ') LIKE LOWER(?)', ["%{$search}%"])
                    ->orWhereRaw('LOWER(' . $grammar->wrap('alias') . ') LIKE LOWER(?)', ["%{$search}%"]);
            }))
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return Response::api(
            message: __('influencers::messages.influencers_fetched'),
            data: InfluencerResource::collection($influencers)->response()->getData(true),
        );
    }

    public function store(StoreInfluencerRequest $request, CodeGenerator $generator): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'create', Influencer::class);

        $data = $request->validated();
        try {
            $influencer = Influencer::create(collect($data)->except('campaign_id')->all());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['alias' => __('validation.unique', ['attribute' => 'alias'])]);
        }

        // The suggested code is not saved until the admin confirms it via POST codes.
        $params = [];
        if (! empty($data['campaign_id'])) {
            $params['suggested_code'] = $generator->suggest($influencer->alias, DiscountCampaign::findOrFail($data['campaign_id']));
        }

        return Response::api(
            message: __('influencers::messages.influencer_created'),
            data: new InfluencerResource($influencer),
            code: 201,
            params: $params,
        );
    }

    public function show(Influencer $influencer): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'view', $influencer);

        return Response::api(
            message: __('influencers::messages.influencer_fetched'),
            data: new InfluencerResource($influencer->load('codes.campaign')),
        );
    }

    public function update(StoreInfluencerRequest $request, Influencer $influencer): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'update', $influencer);

        try {
            $influencer->update(collect($request->validated())->except('campaign_id')->all());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['alias' => __('validation.unique', ['attribute' => 'alias'])]);
        }

        return Response::api(
            message: __('influencers::messages.influencer_updated'),
            data: new InfluencerResource($influencer->load('codes.campaign')),
        );
    }

    public function destroy(Influencer $influencer): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'delete', $influencer);

        $influencer->delete();

        return Response::api(message: __('influencers::messages.influencer_deleted'));
    }
}
