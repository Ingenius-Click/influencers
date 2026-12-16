<?php

namespace Ingenius\Influencers\Tests\Feature\Report;

use Illuminate\Support\Facades\DB;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Models\InfluencerOrderAttribution;
use Ingenius\Influencers\Tests\Support\TestUser;
use Ingenius\Influencers\Tests\TestCase;
use OpenSpout\Reader\XLSX\Reader;

/** REQ-007 · CONTRATOS §1 (report): sales = paid + completed; pending = new; cancelled; other. */
class InfluencerReportTest extends TestCase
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

    private function actingWith(array $permissions): static
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = $permissions;

        return $this->actingAs($user, 'sanctum');
    }

    private function attributedOrder(string $status, int $totalCents, int $units, string $date = '2026-12-10 12:00:00'): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => uniqid('O'), 'customer_name' => 'Eva', 'customer_email' => 'eva@example.com',
            'items_subtotal' => $totalCents, 'total_amount' => $totalCents, 'current_base_currency' => 'USD',
            'currency' => 'USD', 'exchange_rate' => 1, 'status' => $status, 'created_at' => $date, 'updated_at' => $date,
        ]);

        InfluencerOrderAttribution::create([
            'order_id' => $orderId, 'influencer_id' => $this->influencer->id, 'influencer_code_id' => $this->code->id,
            'code' => 'ANANAV', 'campaign_id' => $this->campaign->id, 'units' => $units, 'discount_total_cents' => 100,
            'is_manual' => false,
        ]);
    }

    private function seedOrders(): void
    {
        $this->attributedOrder('paid', 1000, 1);
        $this->attributedOrder('completed', 2000, 2);
        $this->attributedOrder('new', 3000, 3);
        $this->attributedOrder('cancelled', 4000, 4);
        $this->attributedOrder('refunded', 5000, 5);
    }

    /** REQ-007: sales = paid + completed, the other columns add up to the total. */
    public function test_report_groups_by_order_status(): void
    {
        $this->seedOrders();
        $this->actingWith(['influencers.report.view']);

        $row = $this->getJson('/api/influencers/report?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame('ana', $row['influencer_alias']);
        $this->assertSame('Navidad', $row['campaign_name']);
        $this->assertSame('USD', $row['currency']);
        $this->assertSame([2, 3, 3000], [$row['sales_orders'], $row['sales_units'], $row['sales_amount_cents']]);
        $this->assertSame([1, 3, 3000], [$row['pending_orders'], $row['pending_units'], $row['pending_amount_cents']]);
        $this->assertSame([1, 4, 4000], [$row['cancelled_orders'], $row['cancelled_units'], $row['cancelled_amount_cents']]);
        $this->assertSame([1, 5, 5000], [$row['other_orders'], $row['other_units'], $row['other_amount_cents']]);
        $this->assertSame([5, 15, 15000], [$row['total_orders'], $row['total_units'], $row['total_amount_cents']]);
    }

    /** REQ-007: the date range is applied on the order date (both ends inclusive). */
    public function test_report_range_excludes_orders_outside(): void
    {
        $this->attributedOrder('paid', 1000, 1, '2026-12-01 00:00:00');
        $this->attributedOrder('paid', 2000, 1, '2026-12-31 23:59:59');
        $this->attributedOrder('paid', 4000, 1, '2026-11-30 23:59:59');
        $this->attributedOrder('paid', 8000, 1, '2027-01-01 00:00:00');
        $this->actingWith(['influencers.report.view']);

        $this->getJson('/api/influencers/report?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.0.sales_orders', 2)
            ->assertJsonPath('data.0.sales_amount_cents', 3000);

        $this->getJson('/api/influencers/report?from=2025-01-01&to=2025-01-31')->assertOk()->assertJsonCount(0, 'data');
    }

    /** REQ-007: the xlsx export has the same columns and figures as the JSON. */
    public function test_export_xlsx_matches_json(): void
    {
        $this->seedOrders();
        $this->actingWith(['influencers.report.view']);

        $json = $this->getJson('/api/influencers/report?from=2026-12-01&to=2026-12-31')->json('data.0');

        $response = $this->get('/api/influencers/report/export?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));

        $path = tempnam(sys_get_temp_dir(), 'irx') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $reader = new Reader();
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();
        @unlink($path);

        $this->assertCount(2, $rows);
        $this->assertSame(__('influencers::report.columns.influencer_alias'), $rows[0][0]);
        $header = array_combine(\Ingenius\Influencers\Exports\InfluencerReportXlsx::COLUMNS, $rows[0]);
        $this->assertStringContainsString('Attributed orders amount', $header['sales_amount_cents']);
        $this->assertStringContainsString('Attributed orders amount', $header['total_amount_cents']);
        $data = array_combine(\Ingenius\Influencers\Exports\InfluencerReportXlsx::COLUMNS, $rows[1]);
        // JSON amounts are cents; the xlsx shows currency units (same figure as the screen).
        $this->assertEquals(30.0, $data['sales_amount_cents']);
        foreach ($data as $key => $value) {
            $expected = str_ends_with($key, '_amount_cents') ? $json[$key] / 100 : $json[$key];
            $this->assertEquals($expected, $value, $key);
        }
    }

    /** E2E bug: 1700000 cents must be exported as 17000 (currency units), not 1700000. */
    public function test_export_amounts_in_currency_units(): void
    {
        $this->attributedOrder('completed', 1700000, 1);
        $this->actingWith(['influencers.report.view']);

        $response = $this->get('/api/influencers/report/export?from=2026-12-01&to=2026-12-31')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'irx') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = new Reader();
        $reader->open($path);
        $values = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $i => $row) {
                if ($i === 2) {
                    $values = array_combine(\Ingenius\Influencers\Exports\InfluencerReportXlsx::COLUMNS, $row->toArray());
                }
            }
            break;
        }
        $reader->close();
        @unlink($path);

        $this->assertEquals(17000, $values['sales_amount_cents']);
        $this->assertEquals(17000, $values['total_amount_cents']);
        $this->assertSame(1, $values['sales_orders']);
    }

    /** Formula injection: text columns are written as text, never as formulas. */
    public function test_export_neutralizes_formulas(): void
    {
        $this->influencer->update(['alias' => '=HYPERLINK("http://x","y")', 'name' => '+1+1']);
        $this->seedOrders();
        $this->actingWith(['influencers.report.view']);

        $response = $this->get('/api/influencers/report/export?from=2026-12-01&to=2026-12-31')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'irx') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $reader = new Reader();
        $reader->open($path);
        $cells = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $i => $row) {
                if ($i === 2) {
                    $cells = $row->getCells();
                }
            }
            break;
        }
        $reader->close();
        @unlink($path);

        $this->assertInstanceOf(\OpenSpout\Common\Entity\Cell\StringCell::class, $cells[0]);
        $this->assertSame('\'=HYPERLINK("http://x","y")', $cells[0]->getValue());
        $this->assertInstanceOf(\OpenSpout\Common\Entity\Cell\StringCell::class, $cells[1]);
        $this->assertSame("'+1+1", $cells[1]->getValue());
    }

    public function test_report_forbidden_without_permission(): void
    {
        $this->actingWith(['influencers.view']);

        $this->getJson('/api/influencers/report?from=2026-12-01&to=2026-12-31')->assertStatus(403);
        $this->get('/api/influencers/report/export?from=2026-12-01&to=2026-12-31')->assertStatus(403);
        // Authorized in the FormRequest, like the other requests: 403 before validation.
        $this->getJson('/api/influencers/report?from=2026-12-31&to=2026-12-01')->assertStatus(403);
    }

    public function test_report_requires_valid_range(): void
    {
        $this->actingWith(['influencers.report.view']);

        $this->getJson('/api/influencers/report?from=2026-12-31&to=2026-12-01')->assertStatus(422)->assertJsonValidationErrors('to');
    }
}
