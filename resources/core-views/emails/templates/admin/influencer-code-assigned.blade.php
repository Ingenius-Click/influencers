{{-- Admin copy (admin_recipients) of influencer.code_assigned; see the customer view for the path rationale. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $subject ?? __('influencers::messages.email.code_assigned_label') }}</title>
</head>
<body style="font-family: Arial, sans-serif; color: #222; line-height: 1.5;">
    <p>{{ __('influencers::messages.email.admin_sent', ['code' => $code->code ?? '', 'alias' => $influencer->alias ?? '', 'campaign' => $campaign->name ?? '']) }}</p>
</body>
</html>
