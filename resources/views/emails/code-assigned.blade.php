{{-- REQ-010: email sent to the influencer with their code (influencers::emails.code-assigned). --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $subject ?? __('influencers::messages.email.code_assigned_label') }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #222; line-height: 1.5;">
    <p>{{ __('influencers::messages.email.greeting', ['name' => $influencer->name ?? '']) }}</p>
    <p>{{ __('influencers::messages.email.intro', ['campaign' => $campaign->name ?? '']) }}</p>
    <p style="font-size: 28px; font-weight: bold; letter-spacing: 4px;">{{ $code->code ?? '' }}</p>
    @if (! empty($campaign->end_date_formatted))
        <p>{{ __('influencers::messages.email.valid_until', ['date' => $campaign->end_date_formatted]) }}</p>
    @endif
</body>
</html>
