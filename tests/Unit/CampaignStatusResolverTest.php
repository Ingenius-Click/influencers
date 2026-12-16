<?php

namespace Ingenius\Influencers\Tests\Unit;

use Ingenius\Influencers\Services\CampaignStatusResolver;
use Ingenius\Influencers\Tests\TestCase;

/** REQ-002 · DEC-011 */
class CampaignStatusResolverTest extends TestCase
{
    private function statusFor(array $attrs): string
    {
        return app(CampaignStatusResolver::class)->status($this->makeCampaign($attrs));
    }

    public function test_active(): void
    {
        $this->assertSame(CampaignStatusResolver::ACTIVE, $this->statusFor([]));
    }

    public function test_finished(): void
    {
        $this->assertSame(CampaignStatusResolver::FINISHED, $this->statusFor(['end_date' => now()->subMinute()]));
    }

    public function test_paused(): void
    {
        $this->assertSame(CampaignStatusResolver::PAUSED, $this->statusFor(['is_active' => false]));
    }

    public function test_scheduled(): void
    {
        $this->assertSame(CampaignStatusResolver::SCHEDULED, $this->statusFor(['start_date' => now()->addDay(), 'end_date' => now()->addDays(2)]));
    }

    public function test_paused_wins_over_scheduled(): void
    {
        $this->assertSame(CampaignStatusResolver::PAUSED, $this->statusFor(['is_active' => false, 'start_date' => now()->addDay(), 'end_date' => now()->addDays(2)]));
    }

    public function test_finished_wins_over_paused(): void
    {
        $this->assertSame(CampaignStatusResolver::FINISHED, $this->statusFor(['is_active' => false, 'end_date' => now()->subMinute()]));
    }
}
