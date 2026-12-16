<?php

namespace Ingenius\Influencers\Tests\Feature\Storefront;

use Illuminate\Support\Facades\DB;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Tests\Support\UsesTenantFeatures;
use Ingenius\Influencers\Tests\TestCase;
use Ingenius\Products\Models\Category;
use Ingenius\Products\Models\Product;
use Ingenius\Products\Providers\ProductsServiceProvider;
use Ingenius\Storefront\Providers\StorefrontServiceProvider;

/**
 * Real storefront endpoints (sibling package ../storefront, autoloaded only for tests: storefront
 * has no installable test suite, its testbench ^9 does not resolve with Laravel 12).
 * InfluencerCodeMiddleware is the real one, mounted by TenantMiddlewareManager on storefront routes.
 *
 * REQ-003/004/008 · RISK-001 · RISK-003
 */
class StorefrontInfluencerTest extends TestCase
{
    use UsesTenantFeatures;

    private const FEATURES = ['influencer-codes', 'calculate-discounts', 'list-shop-products'];

    private int $target;
    private int $inCategory;
    private int $other;
    private DiscountCampaign $campaign;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        spl_autoload_register(function (string $class) {
            $prefix = 'Ingenius\\Storefront\\';
            if (str_starts_with($class, $prefix)) {
                $file = __DIR__ . '/../../../../storefront/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
    }

    protected function getPackageProviders($app)
    {
        return [
            ...parent::getPackageProviders($app),
            ProductsServiceProvider::class,
            StorefrontServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('media-library.media_model', \Spatie\MediaLibrary\MediaCollections\Models\Media::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withTenantFeatures(self::FEATURES);

        $this->target = $this->product('Gorra', 'GOR1');
        $this->inCategory = $this->product('Camiseta', 'CAM1');
        $this->other = $this->product('Taza', 'TAZ1');

        $category = Category::create(['name' => 'Ropa', 'slug' => 'ropa']);
        DB::table('products_categories')->insert(['product_id' => $this->inCategory, 'category_id' => $category->id]);

        $this->campaign = $this->makeCampaign(['discount_value' => 20]);
        $this->campaign->targets()->create(['targetable_type' => Product::class, 'targetable_id' => $this->target, 'target_action' => 'apply_to']);
        $this->campaign->targets()->create(['targetable_type' => Category::class, 'targetable_id' => $category->id, 'target_action' => 'apply_to']);

        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        InfluencerCode::create(['influencer_id' => $influencer->id, 'campaign_id' => $this->campaign->id, 'code' => 'ANANAV']);
    }

    private function product(string $name, string $sku): int
    {
        return Product::create([
            'name' => $name, 'sku' => $sku, 'slug' => strtolower($sku), 'regular_price' => 10000, 'sale_price' => 10000,
            'visible' => true, 'handle_stock' => false, 'short_description' => 'x', 'description' => 'x', 'unit_of_measurement' => 'unit',
        ])->id;
    }

    private function listedIds($response): array
    {
        $ids = collect($response->json('data.data') ?? $response->json('data'))->pluck('id')->all();
        sort($ids);

        return $ids;
    }

    public function test_listing_with_influencer_filter_and_valid_header_returns_only_targets(): void
    {
        $response = $this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ananav'])->assertOk();

        $this->assertSame([$this->target, $this->inCategory], $this->listedIds($response));
    }

    public function test_listing_with_invalid_code_is_the_normal_listing(): void
    {
        $response = $this->getJson('/api/shop/products?influencer=NOPE', ['X-Influencer-Code' => 'NOPE'])->assertOk();

        $this->assertSame([$this->target, $this->inCategory, $this->other], $this->listedIds($response));
    }

    public function test_listing_with_paused_campaign_is_the_normal_listing(): void
    {
        $this->campaign->update(['is_active' => false]);

        $response = $this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk();

        $this->assertSame([$this->target, $this->inCategory, $this->other], $this->listedIds($response));
    }

    public function test_detail_without_header_leaks_nothing(): void
    {
        $data = $this->getJson("/api/shop/products/{$this->target}")->assertOk()->json('data');

        $this->assertArrayNotHasKey('influencer', $data);
        $conditionals = collect($data['discounts']['conditionals_no_stackable'] ?? []);
        $this->assertFalse($conditionals->contains('campaign_id', $this->campaign->id));
        $this->assertSame(10000, $data['sale_price']);
    }

    public function test_detail_with_header_shows_promotional_price(): void
    {
        $data = $this->getJson("/api/shop/products/{$this->target}", ['X-Influencer-Code' => 'ANANAV'])->assertOk()->json('data');

        $this->assertSame([
            'code' => 'ANANAV',
            'price' => 8000,
            'regular_price' => 10000,
            'message_key' => 'influencer.exclusive_price',
        ], $data['influencer']);
    }

    public function test_detail_with_header_of_non_target_product_has_no_influencer_key(): void
    {
        $data = $this->getJson("/api/shop/products/{$this->other}", ['X-Influencer-Code' => 'ANANAV'])->assertOk()->json('data');

        $this->assertArrayNotHasKey('influencer', $data);
    }

    public function test_header_is_ignored_when_tenant_lacks_the_feature(): void
    {
        $this->withTenantFeatures(['calculate-discounts', 'list-shop-products']);

        $list = $this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk();
        $this->assertSame([$this->target, $this->inCategory, $this->other], $this->listedIds($list));

        $data = $this->getJson("/api/shop/products/{$this->target}", ['X-Influencer-Code' => 'ANANAV'])->assertOk()->json('data');
        $this->assertArrayNotHasKey('influencer', $data);
        $this->assertSame(10000, $data['sale_price']);
    }

    public function test_second_request_without_code_does_not_inherit_price(): void
    {
        $with = $this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk();
        $this->assertSame([8000], collect($with->json('data.data'))->where('id', $this->target)->pluck('sale_price')->all());

        $without = $this->getJson('/api/shop/products')->assertOk();
        $this->assertSame([10000], collect($without->json('data.data'))->where('id', $this->target)->pluck('sale_price')->all());

        $detail = $this->getJson("/api/shop/products/{$this->target}")->assertOk()->json('data');
        $this->assertSame(10000, $detail['sale_price']);
        $this->assertArrayNotHasKey('influencer', $detail);
    }
}
