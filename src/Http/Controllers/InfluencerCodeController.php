<?php

namespace Ingenius\Influencers\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\ValidationException;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Core\Http\Controllers\Controller;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Core\Models\NotificationConfiguration;
use Ingenius\Influencers\Events\InfluencerCodeAssignedEvent;
use Ingenius\Influencers\Http\Requests\InfluencerCodeRequest;
use Ingenius\Influencers\Http\Requests\SuggestCodeRequest;
use Ingenius\Influencers\Http\Resources\InfluencerCodeResource;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Models\InfluencerOrderAttribution;
use Ingenius\Influencers\Services\CampaignStatusResolver;
use Ingenius\Influencers\Services\CodeGenerator;

class InfluencerCodeController extends Controller
{
    use AuthorizesRequests;

    public function store(InfluencerCodeRequest $request, Influencer $influencer): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'update', $influencer);

        $code = $this->persist(fn () => $influencer->codes()->create($request->validated()));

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

        $this->persist(fn () => $code->update($request->validated()));

        return Response::api(
            message: __('influencers::messages.code_updated'),
            data: new InfluencerCodeResource($code->load('campaign')),
        );
    }

    public function destroy(Influencer $influencer, InfluencerCode $code): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'update', $influencer);
        abort_unless($code->influencer_id === $influencer->id, 404);

        // Codes with attributed orders cannot be deleted (the report depends on them).
        if (InfluencerOrderAttribution::query()->where('influencer_code_id', $code->id)->exists()) {
            throw ValidationException::withMessages(['code' => __('influencers::messages.code.has_attributions')]);
        }

        $code->delete();

        return Response::api(message: __('influencers::messages.code_deleted'));
    }

    /**
     * Turns a unique-index race (validated, then taken by a concurrent request) into a 422.
     */
    protected function persist(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException $e) {
            // sqlite: "influencer_codes.code"; mysql/pgsql: index "influencer_codes_code_unique".
            $message = $e->getMessage();
            $field = str_contains($message, 'influencer_codes.code') || str_contains($message, 'influencer_codes_code_unique')
                ? 'code'
                : 'campaign_id';
            throw ValidationException::withMessages([$field => $field === 'code'
                ? __('influencers::messages.code.taken')
                : __('influencers::messages.code.campaign_taken')]);
        }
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

    /**
     * Manual invoice selector (REQ-009, CONTRATOS §1): codes that can be used now
     * (code and influencer active, campaign status active).
     */
    public function actives(CampaignStatusResolver $statuses): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'selectCode', Influencer::class);

        $codes = InfluencerCode::query()
            ->with(['influencer:id,alias', 'campaign'])
            ->where('status', 'active')
            ->whereHas('influencer', fn ($q) => $q->where('status', Influencer::STATUS_ACTIVE))
            ->orderBy('code')
            ->get()
            ->filter(fn (InfluencerCode $code) => $code->campaign && $statuses->status($code->campaign) === CampaignStatusResolver::ACTIVE)
            ->map(fn (InfluencerCode $code) => [
                'id' => $code->id,
                'code' => $code->code,
                'influencer_alias' => $code->influencer->alias,
                'campaign_name' => $code->campaign->name,
            ])
            ->values();

        return Response::api(message: __('influencers::messages.active_codes_fetched'), data: $codes);
    }

    /**
     * REQ-010: emails the code to its influencer (event influencer.code_assigned). core only
     * sends with an enabled configuration (NotificationDispatcherService:48-53), so without
     * one this answers 409 instead of failing silently.
     */
    public function send(InfluencerCode $code): JsonResponse
    {
        $this->authorizeForUser(AuthHelper::getUser(), 'sendCode', Influencer::class);

        $enabled = NotificationConfiguration::query()
            ->where('event_key', InfluencerCodeAssignedEvent::KEY)
            ->where('channel', 'email')
            ->where('is_enabled', true)
            ->exists();

        if (! $enabled) {
            return Response::api(message: __('influencers::messages.send.notifications_disabled'), code: 409);
        }

        if (empty($code->influencer?->email)) {
            throw ValidationException::withMessages(['email' => __('influencers::messages.send.no_email')]);
        }

        event(new InfluencerCodeAssignedEvent($code));

        return Response::api(message: __('influencers::messages.code_sent'));
    }
}
