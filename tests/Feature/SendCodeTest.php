<?php

namespace Ingenius\Influencers\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Ingenius\Core\Mail\EventNotificationMailable;
use Ingenius\Core\Models\NotificationConfiguration;
use Ingenius\Core\Services\EventRegistryService;
use Ingenius\Core\Support\Recipient;
use Ingenius\Influencers\Events\InfluencerCodeAssignedEvent;
use Ingenius\Influencers\Initializers\InfluencersTenantInitializer;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Notifications\Resolvers\InfluencerRecipientResolver;
use Ingenius\Influencers\Tests\Support\TestUser;
use Ingenius\Influencers\Tests\TestCase;

/** REQ-010 · DEC-016 · CONTRATOS §1 (send, selector) */
class SendCodeTest extends TestCase
{
    private InfluencerCode $code;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        // Same singleton binding as core's CoreServiceProvider (not loaded here).
        $app->singleton(EventRegistryService::class, fn () => new EventRegistryService());
    }

    protected function defineDatabaseMigrations()
    {
        parent::defineDatabaseMigrations();
        foreach (['2025_12_23_000001_create_notification_configurations_table.php', '2025_12_23_000003_create_notification_templates_table.php'] as $file) {
            $this->artisan('migrate', ['--path' => realpath(__DIR__ . '/../../../core/database/migrations/tenant/' . $file), '--realpath' => true])->run();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $campaign = $this->makeCampaign(['name' => 'Navidad']);
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'email' => 'ana@example.com', 'status' => 'active']);
        $this->code = InfluencerCode::create(['influencer_id' => $influencer->id, 'campaign_id' => $campaign->id, 'code' => 'ANANAV']);
    }

    private function actingWith(array $permissions): static
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = $permissions;

        return $this->actingAs($user, 'sanctum');
    }

    /** REQ-010: with the configuration enabled the event is fired. */
    public function test_send_fires_event_when_notification_enabled(): void
    {
        app(InfluencersTenantInitializer::class)->enableNotifications();
        Event::fake([InfluencerCodeAssignedEvent::class]);
        $this->actingWith(['influencers.codes.send']);

        $this->postJson("/api/influencers/codes/{$this->code->id}/send")->assertOk();

        Event::assertDispatched(InfluencerCodeAssignedEvent::class, fn ($e) => $e->getCode()->is($this->code));
    }

    /** REQ-010: without an enabled configuration → 409 with a clear message, nothing sent. */
    public function test_send_409_when_notification_disabled(): void
    {
        Event::fake([InfluencerCodeAssignedEvent::class]);
        $this->actingWith(['influencers.codes.send']);

        $this->postJson("/api/influencers/codes/{$this->code->id}/send")
            ->assertStatus(409)
            ->assertJsonPath('message', __('influencers::messages.send.notifications_disabled'));

        NotificationConfiguration::query()->update(['is_enabled' => false]);
        app(InfluencersTenantInitializer::class)->enableNotifications();
        NotificationConfiguration::query()->update(['is_enabled' => false]);
        $this->postJson("/api/influencers/codes/{$this->code->id}/send")->assertStatus(409);

        Event::assertNotDispatched(InfluencerCodeAssignedEvent::class);
    }

    public function test_send_403_without_permission(): void
    {
        app(InfluencersTenantInitializer::class)->enableNotifications();
        Event::fake([InfluencerCodeAssignedEvent::class]);
        $this->actingWith(['influencers.view', 'influencers.edit']);

        $this->postJson("/api/influencers/codes/{$this->code->id}/send")->assertStatus(403);

        Event::assertNotDispatched(InfluencerCodeAssignedEvent::class);
    }

    public function test_send_422_when_influencer_has_no_email(): void
    {
        app(InfluencersTenantInitializer::class)->enableNotifications();
        $this->code->influencer->update(['email' => null]);
        $this->actingWith(['influencers.codes.send']);

        $this->postJson("/api/influencers/codes/{$this->code->id}/send")->assertStatus(422);
    }

    /** DEC-016: the initializer creates one enabled email configuration and is idempotent. */
    public function test_initializer_enables_configuration_once(): void
    {
        $initializer = app(InfluencersTenantInitializer::class);
        $initializer->enableNotifications();
        $initializer->enableNotifications();

        $configs = NotificationConfiguration::query()->where('event_key', InfluencerCodeAssignedEvent::KEY)->get();
        $this->assertCount(1, $configs);
        $this->assertTrue($configs[0]->is_enabled);
        $this->assertTrue($configs[0]->notify_customer);
        $this->assertSame('email', $configs[0]->channel);
    }

    /** DEC-016: command for existing tenants (runs per tenant with tenancy; not executed here). */
    public function test_enable_notifications_command_is_registered(): void
    {
        $this->assertArrayHasKey('influencers:enable-notifications', \Illuminate\Support\Facades\Artisan::all());
    }

    /** REQ-010: event registered with the resolver; the influencer is the recipient and the view renders the code. */
    public function test_event_is_registered_and_email_renders_code(): void
    {
        $registry = app(EventRegistryService::class);
        $meta = $registry->getByKey(InfluencerCodeAssignedEvent::KEY);
        $this->assertSame('influencer.code_assigned', $registry->get(InfluencerCodeAssignedEvent::class)['key']);
        $this->assertSame(InfluencerRecipientResolver::class, $meta['recipient_resolver']);
        $this->assertSame(['email'], $meta['default_channels']);

        $event = new InfluencerCodeAssignedEvent($this->code);
        $resolver = new InfluencerRecipientResolver();
        $recipients = $resolver->resolve($event);
        $this->assertCount(1, $recipients);
        $this->assertSame('ana@example.com', $recipients[0]->getEmail());

        $mail = new EventNotificationMailable($event, [
            'recipient' => $recipients[0],
            'notification_data' => $resolver->getNotificationData($event),
        ]);
        $html = $mail->render();
        $this->assertStringContainsString('ANANAV', $html);
        $this->assertStringContainsString('Navidad', $html);
        $this->assertStringContainsString('Ana', $html);
    }

    /** Admin recipients: the admin view exists and renders. */
    public function test_admin_email_renders(): void
    {
        $event = new InfluencerCodeAssignedEvent($this->code);
        $admin = new Recipient(name: null, email: 'admin@example.com', isCustomer: false);
        $mail = new EventNotificationMailable($event, [
            'recipient' => $admin,
            'notification_data' => (new InfluencerRecipientResolver())->getNotificationData($event),
        ]);

        $html = $mail->render();
        $this->assertStringContainsString('ANANAV', $html);
        $this->assertStringContainsString('@ana', $html);
        $this->assertStringContainsString('Navidad', $html);
    }

    /** 409 only looks at the email channel configuration. */
    public function test_send_409_when_only_non_email_channel_enabled(): void
    {
        NotificationConfiguration::create(['event_key' => InfluencerCodeAssignedEvent::KEY, 'event_name' => 'x', 'channel' => 'sms', 'is_enabled' => true]);
        $this->actingWith(['influencers.codes.send']);

        $this->postJson("/api/influencers/codes/{$this->code->id}/send")->assertStatus(409);
    }

    /** REQ-009 selector: invoices.create-manual alone is enough; neither permission → 403. */
    public function test_actives_allowed_with_manual_invoice_permission(): void
    {
        $this->actingWith(['invoices.create-manual']);
        $this->getJson('/api/influencers/codes/actives')->assertOk()
            ->assertExactJson([
                'message' => __('influencers::messages.active_codes_fetched'),
                'data' => [['id' => $this->code->id, 'code' => 'ANANAV', 'influencer_alias' => 'ana', 'campaign_name' => 'Navidad']],
            ]);

        $this->actingWith(['influencers.codes.send']);
        $this->getJson('/api/influencers/codes/actives')->assertStatus(403);
    }

    /** The selector is gated by influencer-codes (package tests replace the feature middleware, so check the route). */
    public function test_actives_route_requires_influencer_codes_feature(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/influencers/codes/actives');
        $middleware = $route->gatherMiddleware();

        $this->assertContains('tenant.has.feature:influencer-codes', $middleware);
        $this->assertNotContains('tenant.has.feature:manage-influencers', $middleware);
    }

    /** REQ-009 selector: only usable codes (code, influencer and campaign active). */
    public function test_actives_lists_only_usable_codes(): void
    {
        $paused = $this->makeCampaign(['name' => 'Pausada', 'is_active' => false]);
        InfluencerCode::create(['influencer_id' => $this->code->influencer_id, 'campaign_id' => $paused->id, 'code' => 'ANAPAU']);
        $other = $this->makeCampaign(['name' => 'Verano']);
        InfluencerCode::create(['influencer_id' => $this->code->influencer_id, 'campaign_id' => $other->id, 'code' => 'ANAVER', 'status' => 'inactive']);
        $this->actingWith(['influencers.view']);

        $this->getJson('/api/influencers/codes/actives')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', [
                'id' => $this->code->id, 'code' => 'ANANAV', 'influencer_alias' => 'ana', 'campaign_name' => 'Navidad',
            ]);

        $this->actingWith([]);
        $this->getJson('/api/influencers/codes/actives')->assertStatus(403);
    }
}
