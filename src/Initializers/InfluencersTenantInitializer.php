<?php

namespace Ingenius\Influencers\Initializers;

use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Ingenius\Core\Interfaces\TenantInitializer;
use Ingenius\Core\Models\NotificationConfiguration;
use Ingenius\Core\Models\Tenant;
use Ingenius\Influencers\Events\InfluencerCodeAssignedEvent;

/**
 * DEC-016: new tenants get the influencer.code_assigned email enabled (core only sends
 * notifications with an enabled NotificationConfiguration, NotificationDispatcherService:48-53).
 * Existing tenants: php artisan influencers:enable-notifications {tenant?}.
 */
class InfluencersTenantInitializer implements TenantInitializer
{
    public function initialize(Tenant $tenant, Command $command): void
    {
        $this->enableNotifications();
        $command->info('Influencer code email notification enabled');
    }

    public function initializeViaRequest(Tenant $tenant, Request $request): void
    {
        $this->enableNotifications();
    }

    public function rules(): array
    {
        return [];
    }

    /** Creates the enabled email configuration once (idempotent; an existing one is left as is). */
    public function enableNotifications(): NotificationConfiguration
    {
        return NotificationConfiguration::query()->firstOrCreate(
            ['event_key' => InfluencerCodeAssignedEvent::KEY, 'channel' => 'email'],
            [
                'event_name' => __('influencers::messages.email.code_assigned_label'),
                'is_enabled' => true,
                'notify_customer' => true,
                'admin_recipients' => [],
            ],
        );
    }

    public function getPriority(): int
    {
        return 10;
    }

    public function getName(): string
    {
        return 'Influencer notifications';
    }

    public function getPackageName(): string
    {
        return 'influencers';
    }
}
