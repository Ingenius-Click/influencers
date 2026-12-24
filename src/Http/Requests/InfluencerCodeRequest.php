<?php

namespace Ingenius\Influencers\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Ingenius\Auth\Helpers\AuthHelper;
use Illuminate\Validation\Rule;
use Ingenius\Influencers\Services\CodeValidator;

class InfluencerCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $influencer = $this->route('influencer');

        return $influencer && Gate::forUser(AuthHelper::getUser())->allows('update', $influencer);
    }

    public function rules(): array
    {
        $codeModel = $this->route('code');
        $creating = $codeModel === null;
        $influencer = $this->route('influencer');

        return [
            'campaign_id' => $creating ? [
                'required', 'integer', Rule::exists('discount_campaigns', 'id')->where('requires_influencer_code', true)->whereNull('deleted_at'),
                Rule::unique('influencer_codes', 'campaign_id')->where('influencer_id', $influencer?->id),
            ] : ['prohibited'],
            'code' => [
                $creating ? 'required' : 'sometimes', 'string',
                function (string $attribute, mixed $value, \Closure $fail) use ($codeModel) {
                    foreach (app(CodeValidator::class)->validate((string) $value, $codeModel?->id) as $error) {
                        $fail($error);
                    }
                },
            ],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }

    public function messages(): array
    {
        return ['campaign_id.exists' => __('influencers::messages.campaign.not_influencer'), 'campaign_id.unique' => __('influencers::messages.code.campaign_taken')];
    }
}
