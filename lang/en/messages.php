<?php

return [
    'code' => [
        'not_found' => 'Code not found.',
        'format' => 'The code must have 4 to 6 letters or numbers.',
        'taken' => 'That code is already in use.',
        'collision' => 'The code matches the name or SKU of a product, a variant or a category.',
        'campaign_taken' => 'This influencer already has a code for that campaign.',
        'has_attributions' => 'The code has attributed orders and cannot be deleted.',
    ],
    'campaign' => [
        'not_influencer' => 'The campaign is not an influencer campaign.',
        'status' => [
            'active' => 'Active',
            'paused' => 'Paused',
            'scheduled' => 'Scheduled',
            'finished' => 'Finished',
        ],
    ],
    'influencers_fetched' => 'Influencers fetched',
    'influencer_fetched' => 'Influencer fetched',
    'influencer_created' => 'Influencer created',
    'influencer_updated' => 'Influencer updated',
    'influencer_deleted' => 'Influencer deleted',
    'code_created' => 'Code created',
    'code_updated' => 'Code updated',
    'code_deleted' => 'Code deleted',
    'code_resolved' => 'Code resolved',
    'code_suggested' => 'Code suggested',
    'features' => [
        'influencer_report' => 'Influencer report',
    ],
    'report_fetched' => 'Report fetched',
    'active_codes_fetched' => 'Active codes fetched',
    'code_sent' => 'Code sent to the influencer',
    'send' => [
        'notifications_disabled' => 'The code email is disabled: enable the "Influencer code assigned" notification (influencer.code_assigned) in the notification settings.',
        'no_email' => 'The influencer has no email.',
    ],
    'email' => [
        'admin_sent' => 'Code :code was sent to @:alias for the :campaign campaign.',
        'code_assigned_label' => 'Influencer code assigned',
        'code_assigned_description' => 'Sent to the influencer with their code and campaign',
        'greeting' => 'Hello :name,',
        'intro' => 'This is your code for the :campaign campaign:',
        'valid_until' => 'Valid until :date.',
    ],
];
