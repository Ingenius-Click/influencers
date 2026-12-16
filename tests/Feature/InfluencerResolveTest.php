<?php

namespace Ingenius\Influencers\Tests\Feature;

use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Tests\Support\UsesTenantFeatures;
use Ingenius\Influencers\Tests\TestCase;

/** REQ-003 · CONTRATOS §1 resolve · RULE-004/008/010 */
class InfluencerResolveTest extends TestCase
{
    use UsesTenantFeatures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withTenantFeatures(['influencer-codes', 'calculate-discounts']);
    }

    private function code(array $campaignAttrs = [], string $code = 'ANANAV', string $status = 'active'): InfluencerCode
    {
        $campaign = $this->makeCampaign($campaignAttrs);
        $influencer = Influencer::firstOrCreate(['alias' => 'ana'], ['name' => 'Ana', 'status' => 'active']);

        return InfluencerCode::create([
            'influencer_id' => $influencer->id, 'campaign_id' => $campaign->id, 'code' => $code, 'status' => $status,
        ]);
    }

    public function test_valid_code_returns_200_with_code_campaign_and_alias(): void
    {
        $code = $this->code(['name' => 'Navidad']);

        $this->getJson('/api/shop/influencer-codes/ananav')
            ->assertOk()
            ->assertJsonPath('data.code', 'ANANAV')
            ->assertJsonPath('data.campaign.id', $code->campaign_id)
            ->assertJsonPath('data.campaign.name', 'Navidad')
            ->assertJsonPath('data.influencer.alias', 'ana')
            ->assertJsonStructure(['data' => ['campaign' => ['end_date']]]);
    }

    public static function invalidCases(): array
    {
        return [
            'inexistente' => [null],
            'pausada' => [['is_active' => false]],
            'vencida' => [['start_date' => now()->subDays(5), 'end_date' => now()->subDay()]],
            'agotada' => [['max_uses_total' => 1, 'current_uses' => 1]],
            'programada' => [['start_date' => now()->addDay(), 'end_date' => now()->addDays(5)]],
            'no es de influencer' => [['requires_influencer_code' => false]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCases')]
    public function test_invalid_code_returns_neutral_404(?array $campaignAttrs): void
    {
        if ($campaignAttrs !== null) {
            $this->code($campaignAttrs);
        }

        $response = $this->getJson('/api/shop/influencer-codes/ANANAV')->assertNotFound();

        // Same body for every reason: never reveals that a code exists but is expired.
        $this->assertSame(['message' => __('influencers::messages.code.not_found'), 'data' => null], $response->json());
    }

    public function test_inactive_code_and_deleted_influencer_return_404(): void
    {
        $this->code([], 'CODE1', 'inactive');
        $this->getJson('/api/shop/influencer-codes/CODE1')->assertNotFound();

        $code = $this->code([], 'CODE2');
        Influencer::create(['name' => 'Bea', 'alias' => 'bea', 'status' => 'active'])->codes()->save($code);
        $code->refresh()->influencer->delete();
        $this->getJson('/api/shop/influencer-codes/CODE2')->assertNotFound();
    }

    public function test_resolve_is_throttled_at_10_per_minute(): void
    {
        $this->code();

        for ($i = 1; $i <= 10; $i++) {
            $this->getJson('/api/shop/influencer-codes/ANANAV')->assertOk();
        }

        $this->getJson('/api/shop/influencer-codes/ANANAV')->assertStatus(429);
    }

    public function test_404_body_is_identical_for_every_invalid_case(): void
    {
        $bodies = [$this->getJson('/api/shop/influencer-codes/NOEXIS')->assertNotFound()->getContent()];

        $cases = ['PAUS1' => ['is_active' => false], 'VENC1' => ['start_date' => now()->subDays(5), 'end_date' => now()->subDay()],
            'AGOT1' => ['max_uses_total' => 1, 'current_uses' => 1]];
        foreach ($cases as $code => $attrs) {
            $this->code($attrs, $code);
            $bodies[] = $this->getJson("/api/shop/influencer-codes/{$code}")->assertNotFound()->getContent();
        }

        $this->assertCount(1, array_unique($bodies));
    }
}
