<?php

namespace Ingenius\Influencers\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Influencers\Models\Influencer;

class InfluencerReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser(AuthHelper::getUser())->allows('viewReport', Influencer::class);
    }

    public function rules(): array
    {
        return [
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ];
    }
}
