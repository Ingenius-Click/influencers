<?php

namespace Ingenius\Influencers\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Influencers\Models\Influencer;

class SuggestCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser(AuthHelper::getUser())->allows('create', Influencer::class);
    }

    public function rules(): array
    {
        return [
            'alias' => ['required', 'string', 'max:255'],
            'campaign_id' => ['required', 'integer', 'exists:discount_campaigns,id'],
        ];
    }
}
