<?php

namespace Ingenius\Influencers\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Influencers\Models\Influencer;
use Illuminate\Validation\Rule;

class StoreInfluencerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $influencer = $this->route('influencer');

        return $influencer
            ? Gate::forUser(AuthHelper::getUser())->allows('update', $influencer)
            : Gate::forUser(AuthHelper::getUser())->allows('create', Influencer::class);
    }

    public function rules(): array
    {
        $influencer = $this->route('influencer');
        $required = $influencer ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:255'],
            'alias' => [$required, 'string', 'max:255', Rule::unique('influencers', 'alias')->ignore($influencer?->id)],
            'social_network' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'campaign_id' => ['nullable', 'integer', Rule::exists('discount_campaigns', 'id')->where('requires_influencer_code', true)->whereNull('deleted_at')],
        ];
    }

    public function messages(): array
    {
        return ['campaign_id.exists' => __('influencers::messages.campaign.not_influencer')];
    }
}
