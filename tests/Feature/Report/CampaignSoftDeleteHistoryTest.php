<?php

namespace Ingenius\Influencers\Tests\Feature\Report;

use Illuminate\Support\Facades\DB;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Models\InfluencerOrderAttribution;
use Ingenius\Influencers\Services\CampaignEligibilityService;
use Ingenius\Influencers\Services\CampaignStatusResolver;
use Ingenius\Influencers\Tests\Support\TestUser;
use Ingenius\Influencers\Tests\TestCase;

/**
 * Borrado lógico de campañas: la campaña deja de aplicar y sus códigos se desactivan,
 * pero pedidos, atribuciones y reporte conservan el historial completo (REQ-006, REQ-007).
 */
class CampaignSoftDeleteHistoryTest extends TestCase
{
    private Influencer $influencer;
    private DiscountCampaign $campaign;
    private InfluencerCode $code;

    protected function defineDatabaseMigrations()
    {
        parent::defineDatabaseMigrations();
        $this->artisan('migrate', ['--path' => realpath(__DIR__ . '/../../../../orders/database/migrations/tenant'), '--realpath' => true])->run();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->campaign = $this->makeCampaign(['name' => 'Navidad']);
        $this->influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->code = InfluencerCode::create(['influencer_id' => $this->influencer->id, 'campaign_id' => $this->campaign->id, 'code' => 'ANANAV']);
    }

    private function attributedOrder(string $status = 'paid'): InfluencerOrderAttribution
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => uniqid('O'), 'customer_name' => 'Eva', 'customer_email' => 'eva@example.com',
            'items_subtotal' => 1000, 'total_amount' => 1000, 'current_base_currency' => 'USD',
            'currency' => 'USD', 'exchange_rate' => 1, 'status' => $status,
            'created_at' => '2026-12-10 12:00:00', 'updated_at' => '2026-12-10 12:00:00',
        ]);

        return InfluencerOrderAttribution::create([
            'order_id' => $orderId, 'influencer_id' => $this->influencer->id, 'influencer_code_id' => $this->code->id,
            'code' => 'ANANAV', 'campaign_id' => $this->campaign->id, 'units' => 1, 'discount_total_cents' => 100,
            'is_manual' => false,
        ]);
    }

    private function admin(array $permissions): static
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = $permissions;

        return $this->actingAs($user, 'sanctum');
    }

    public function test_campaign_with_codes_and_orders_can_be_deleted(): void
    {
        $this->attributedOrder();

        $this->campaign->delete();

        $this->assertTrue(DiscountCampaign::withTrashed()->find($this->campaign->id)->trashed());
    }

    public function test_deleting_deactivates_codes_and_clears_cart_codes(): void
    {
        DB::table('influencer_cart_codes')->insert([
            'influencer_code_id' => $this->code->id, 'campaign_id' => $this->campaign->id,
            'owner_type' => 'user', 'owner_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->campaign->delete();

        $this->assertSame('inactive', $this->code->fresh()->status);
        $this->assertSame(0, DB::table('influencer_cart_codes')->where('campaign_id', $this->campaign->id)->count());
        $this->assertFalse(app(CampaignEligibilityService::class)->checkCode($this->code->fresh())->ok);
    }

    public function test_status_of_deleted_campaign_is_deleted(): void
    {
        $this->campaign->delete();

        $this->assertSame(CampaignStatusResolver::DELETED, app(CampaignStatusResolver::class)->status($this->code->fresh()->campaign));
    }

    public function test_attribution_snapshots_campaign_name_and_alias(): void
    {
        $attribution = $this->attributedOrder();

        $this->assertSame('Navidad', $attribution->fresh()->campaign_name);
        $this->assertSame('ana', $attribution->fresh()->influencer_alias);
    }

    public function test_order_keeps_code_influencer_and_campaign_after_delete_and_rename(): void
    {
        $attribution = $this->attributedOrder();
        $this->campaign->update(['name' => 'Renombrada']);
        $this->campaign->delete();

        $fresh = InfluencerOrderAttribution::with('campaign', 'influencer')->find($attribution->id);

        $this->assertSame('ANANAV', $fresh->code);
        $this->assertSame('ana', $fresh->influencer?->alias);
        $this->assertNotNull($fresh->campaign);
        $this->assertSame('Navidad', $fresh->campaign_name);
    }

    public function test_report_keeps_deleted_campaign_marked(): void
    {
        $this->attributedOrder('paid');
        $this->campaign->delete();
        $this->admin(['influencers.report.view']);

        $row = $this->getJson('/api/influencers/report?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame('Navidad', $row['campaign_name']);
        $this->assertTrue($row['campaign_deleted']);
        $this->assertSame(1, $row['sales_orders']);
    }

    public function test_report_marks_live_campaign_as_not_deleted(): void
    {
        $this->attributedOrder('paid');
        $this->admin(['influencers.report.view']);

        $this->getJson('/api/influencers/report?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.0.campaign_deleted', false);
    }
    public function test_export_marks_deleted_campaign(): void
    {
        $this->attributedOrder('paid');
        $this->campaign->delete();
        $this->admin(['influencers.report.view']);
        app()->setLocale('es');

        $response = $this->get('/api/influencers/report/export?from=2026-12-01&to=2026-12-31')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'irx') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        $this->assertSame('Navidad (eliminada)', $rows[1][2]);
    }
}
