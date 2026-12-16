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
    private Category $category;

    private const STOREFRONT_SRC = __DIR__ . '/../../../../storefront/src/';

    private static bool $autoloadRegistered = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$autoloadRegistered || ! is_dir(self::STOREFRONT_SRC)) {
            return;
        }

        self::$autoloadRegistered = true;
        spl_autoload_register(function (string $class) {
            $prefix = 'Ingenius\\Storefront\\';
            if (str_starts_with($class, $prefix)) {
                $file = self::STOREFRONT_SRC . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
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
        if (! is_dir(self::STOREFRONT_SRC)) {
            $this->markTestSkipped('storefront package not found next to influencers');
        }

        parent::setUp();
        $this->withTenantFeatures(self::FEATURES);

        $this->target = $this->product('Gorra', 'GOR1');
        $this->inCategory = $this->product('Camiseta', 'CAM1');
        $this->other = $this->product('Taza', 'TAZ1');

        $this->category = $category = Category::create(['name' => 'Ropa', 'slug' => 'ropa']);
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

    private function detailInfluencer(string $code, string $ip = '10.0.0.1'): ?array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson("/api/shop/products/{$this->target}", ['X-Influencer-Code' => $code])->assertOk()->json('data.influencer');
    }

    private function exhaustWithInvalidHeaders(string $ip = '10.0.0.1'): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertNull($this->detailInfluencer('NOPE' . $i, $ip));
        }
    }

    /** REQ-003: after 10 invalid codes in a minute the header is ignored, even a valid one. */
    public function test_invalid_header_limit_ignores_even_valid_code(): void
    {
        $this->exhaustWithInvalidHeaders();

        $this->assertNull($this->detailInfluencer('ANANAV'));

        $this->travel(61)->seconds();
        $this->assertSame(8000, $this->detailInfluencer('ANANAV')['price']);
    }

    /** Valid codes never consume the limit. */
    public function test_valid_code_repeated_is_not_limited(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->assertSame(8000, $this->detailInfluencer('ANANAV')['price']);
        }
    }

    /** The limit is per tenant and IP. */
    public function test_invalid_limit_is_per_ip_and_tenant(): void
    {
        $this->exhaustWithInvalidHeaders();

        $this->assertSame(8000, $this->detailInfluencer('ANANAV', '10.0.0.2')['price']);

        tenant()->id = 'other-tenant';
        $this->assertSame(8000, $this->detailInfluencer('ANANAV')['price']);
    }

    /** Over the shared limit the resolve answers the neutral 404 even for a valid code. */
    public function test_resolve_respects_shared_limit(): void
    {
        $this->exhaustWithInvalidHeaders();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->getJson('/api/shop/influencer-codes/ANANAV')
            ->assertStatus(404)->assertJsonPath('message', __('influencers::messages.code.not_found'));

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->getJson('/api/shop/influencer-codes/ANANAV')->assertOk();
    }

    /** Failed resolves share the counter with the header. */
    public function test_invalid_resolves_count_for_the_header_limit(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->getJson('/api/shop/influencer-codes/NOPE' . $i)->assertStatus(404);
        }

        $this->assertNull($this->detailInfluencer('ANANAV'));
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

    /** Replaces the campaign targets and type. */
    /** P1 cap: the label keeps the promo unit price (showcase) and exposes max_units. */
    public function test_detail_and_listing_with_unit_cap_show_promo_price_and_max_units(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0, 'max_units_per_order' => 2], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(6000)],
        ]);

        $expected = ['code' => 'ANANAV', 'price' => 6000, 'regular_price' => 10000, 'message_key' => 'influencer.exclusive_price', 'max_units' => 2];
        $this->assertSame($expected, $this->detail($this->target)['influencer']);

        $listed = collect($this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk()->json('data.data')
            ?? [])->firstWhere('id', $this->target);
        $this->assertSame($expected, $listed['influencer']);

        // RISK-001: still nothing without the header.
        $this->assertArrayNotHasKey('influencer', $this->detail($this->target, []));
    }

    /** Without a cap the label has no max_units (unchanged). */
    public function test_detail_without_unit_cap_has_no_max_units(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(6000)],
        ]);

        $this->assertSame(
            ['code' => 'ANANAV', 'price' => 6000, 'regular_price' => 10000, 'message_key' => 'influencer.exclusive_price'],
            $this->detail($this->target)['influencer']
        );
    }

    private function retarget(array $campaignAttrs, array $targets): void
    {
        $this->campaign->targets()->delete();
        $this->campaign->update($campaignAttrs);
        foreach ($targets as $target) {
            $this->campaign->targets()->create($target + ['target_action' => 'apply_to']);
        }
    }

    private function promo(int $cents): array
    {
        return ['promo_price_cents' => $cents];
    }

    private function filtered(): array
    {
        return $this->listedIds($this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk());
    }

    private function detail(int $id, array $headers = ['X-Influencer-Code' => 'ANANAV']): array
    {
        return $this->getJson("/api/shop/products/{$id}", $headers)->assertOk()->json('data');
    }

    public function test_promotional_campaign_without_targets_targets_nothing(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], []);

        $this->assertSame([], $this->filtered());
        $this->assertArrayNotHasKey('influencer', $this->detail($this->target));
    }

    public function test_promotional_excludes_inside_category_leaves_product_out(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Category::class, 'targetable_id' => $this->category->id, 'metadata' => $this->promo(7000)],
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(7000)],
            ['targetable_type' => Product::class, 'targetable_id' => $this->inCategory, 'target_action' => 'excludes'],
        ]);

        $this->assertSame([$this->target], $this->filtered());
        $this->assertArrayNotHasKey('influencer', $this->detail($this->inCategory));
        $this->assertSame(7000, $this->detail($this->target)['influencer']['price']);
    }

    public function test_promotional_apply_to_without_promo_price_is_not_a_target(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(6000)],
            ['targetable_type' => Product::class, 'targetable_id' => $this->other],
        ]);

        $this->assertSame([$this->target], $this->filtered());
        $this->assertArrayNotHasKey('influencer', $this->detail($this->other));
    }

    public function test_percentage_campaign_without_targets_targets_every_product(): void
    {
        $this->retarget(['discount_type' => 'percentage', 'discount_value' => 20], []);

        $this->assertSame([$this->target, $this->inCategory, $this->other], $this->filtered());
        $this->assertSame(8000, $this->detail($this->other)['influencer']['price']);
    }

    public function test_promo_price_not_below_sale_price_adds_no_influencer(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(12000)],
        ]);

        $this->assertSame([], $this->filtered());
        $this->assertArrayNotHasKey('influencer', $this->detail($this->target));
    }

    public function test_targets_equal_products_discounted_by_the_real_applicator(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Category::class, 'targetable_id' => $this->category->id, 'metadata' => $this->promo(9000)],
            ['targetable_type' => Product::class, 'targetable_id' => $this->other, 'metadata' => $this->promo(10000)],
            ['targetable_type' => Product::class, 'targetable_id' => $this->target],
        ]);
        $campaign = $this->campaign->fresh();

        $items = collect([$this->target, $this->inCategory, $this->other])->map(fn ($id) => [
            'productible_id' => $id, 'productible_type' => Product::class, 'quantity' => 1,
            'base_price_per_unit_in_cents' => 10000, 'base_total_in_cents' => 10000,
        ])->all();
        $result = app(\Ingenius\Discounts\Services\DiscountApplicatorFactory::class)->getApplicator('promotional_price')
            ->apply($campaign, \Ingenius\Discounts\DataTransferObjects\DiscountContext::fromCart(30000, $items));
        $expected = collect($result->affectedItems)->where('discount_amount', '>', 0)->pluck('productible_id')->sort()->values()->all();

        $resolved = app(\Ingenius\Influencers\Services\InfluencerProductService::class)->targetProductIds($campaign);
        sort($resolved);

        $this->assertSame([$this->inCategory], $expected);
        $this->assertSame($expected, $resolved);
    }

    public function test_general_listings_with_valid_header_show_no_influencer_price(): void
    {
        $header = ['X-Influencer-Code' => 'ANANAV'];

        foreach (['/api/shop/products', '/api/shop/products?influencer=OTHER', '/api/shop/best-selling-products'] as $url) {
            $rows = collect($this->getJson($url, $header)->assertOk()->json('data.data') ?? $this->getJson($url, $header)->json('data'));
            $target = $rows->firstWhere('id', $this->target);
            if ($target) {
                $this->assertArrayNotHasKey('influencer', $target, $url);
                $this->assertSame(10000, $target['sale_price'], $url);
            }
            $this->assertFalse($rows->contains(fn ($row) => array_key_exists('influencer', $row)), $url);
        }

        $this->assertSame([$this->target, $this->inCategory, $this->other], $this->listedIds($this->getJson('/api/shop/products', $header)));
    }

    public function test_filtered_listing_shows_influencer_on_cards(): void
    {
        $rows = collect($this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->json('data.data'));

        $this->assertSame(8000, $rows->firstWhere('id', $this->target)['influencer']['price']);
    }

    public function test_price_cache_suffix_is_empty_for_invalid_code(): void
    {
        $service = app(\Ingenius\Influencers\Services\InfluencerProductService::class);
        $context = app(\Ingenius\Influencers\Context\InfluencerContext::class);

        $context->setRequest('NOPE', \Ingenius\Influencers\Context\InfluencerContext::SCOPE_DETAIL);
        $this->assertSame('', $service->priceCacheSuffix(''));

        $context->setRequest('ANANAV', \Ingenius\Influencers\Context\InfluencerContext::SCOPE_DETAIL);
        $this->assertSame('|ic:ANANAV', $service->priceCacheSuffix(''));
    }

    /** Queries run by the influencer hooks for a listing of $n target products (with one variant each). */
    private function hookQueriesFor(int $n): int
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Category::class, 'targetable_id' => $this->category->id, 'metadata' => $this->promo(7000)],
        ]);
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $id = $this->product("P{$n}x{$i}", "SKU{$n}X{$i}");
            DB::table('products_categories')->insert(['product_id' => $id, 'category_id' => $this->category->id]);
            \Ingenius\Products\Models\ProductVariant::create(['product_id' => $id, 'sku' => "V{$n}X{$i}", 'handle_stock' => false]);
            $ids[] = $id;
        }

        $this->app->forgetScopedInstances();
        app(\Ingenius\Influencers\Context\InfluencerContext::class)->setRequest('ANANAV', \Ingenius\Influencers\Context\InfluencerContext::SCOPE_LISTING);
        $service = app(\Ingenius\Influencers\Services\InfluencerProductService::class);
        app(\Ingenius\Influencers\Context\InfluencerContext::class)->codeModel(); // code lookup is not per product

        // The listing warms the price cache in bulk before building the cards (StorefrontController::products).
        app(\Ingenius\Products\Services\ProductPriceCacheService::class)->warmBulkPrices(Product::whereIn('id', $ids)->get()->all());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->filterQuery(Product::query());
        foreach ($ids as $id) {
            $data = $service->extendProductArray([], ['product_id' => $id, 'product_class' => Product::class, 'base_price' => 10000, 'regular_price' => 10000]);
            $this->assertSame(7000, $data['influencer']['price'] ?? null);
        }
        $influencerQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $influencerQueries;
    }

    public function test_hook_queries_do_not_grow_with_listing_size(): void
    {
        $five = $this->hookQueriesFor(5);
        $twenty = $this->hookQueriesFor(20);

        $this->assertSame($five, $twenty, "Influencer hook queries: 5 products = {$five}, 20 products = {$twenty}");
    }

    public function test_promo_target_for_every_product_only_counts_products_above_promo(): void
    {
        $cheap = Product::create([
            'name' => 'Chapa', 'sku' => 'CHA1', 'slug' => 'cha1', 'regular_price' => 500, 'sale_price' => 500,
            'visible' => true, 'handle_stock' => false, 'short_description' => 'x', 'description' => 'x', 'unit_of_measurement' => 'unit',
        ])->id;
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => null, 'metadata' => $this->promo(1000)],
            ['targetable_type' => Product::class, 'targetable_id' => $this->other, 'target_action' => 'excludes'],
        ]);

        $this->assertSame([$this->target, $this->inCategory], $this->filtered());
        $this->assertNotContains($cheap, $this->filtered());
    }

    /**
     * Variations do NOT carry an `influencer` key: the label goes on the product; each
     * variation brings its discounted sale_price (the campaign price) with the code.
     */
    public function test_variations_of_detail_carry_the_influencer_price(): void
    {
        $variant = \Ingenius\Products\Models\ProductVariant::create(['product_id' => $this->target, 'sku' => 'GOR1-V', 'handle_stock' => false]);

        $with = collect($this->getJson("/api/shop/products/{$this->target}/variations", ['X-Influencer-Code' => 'ANANAV'])->assertOk()->json('data'));
        $without = collect($this->getJson("/api/shop/products/{$this->target}/variations")->assertOk()->json('data'));

        $this->assertSame(8000, $with->firstWhere('id', $variant->id)['sale_price']);
        $this->assertSame(10000, $without->firstWhere('id', $variant->id)['sale_price']);
        $this->assertArrayNotHasKey('influencer', $with->firstWhere('id', $variant->id));
    }

    private function cardFor(int $productId, int $basePrice): array
    {
        $this->app->forgetScopedInstances();
        app(\Ingenius\Influencers\Context\InfluencerContext::class)->setRequest('ANANAV', \Ingenius\Influencers\Context\InfluencerContext::SCOPE_LISTING);

        return app(\Ingenius\Influencers\Services\InfluencerProductService::class)->extendProductArray([], [
            'product_id' => $productId, 'product_class' => Product::class, 'base_price' => $basePrice, 'regular_price' => $basePrice,
        ]);
    }

    private function variant(int $productId, ?int $salePrice, string $sku): void
    {
        \Ingenius\Products\Models\ProductVariant::create(['product_id' => $productId, 'sku' => $sku, 'sale_price' => $salePrice, 'handle_stock' => false]);
    }

    public function test_card_price_ignores_more_expensive_variant_percentage(): void
    {
        $this->variant($this->target, 15000, 'GOR1-V');

        $this->assertSame(8000, $this->cardFor($this->target, 10000)['influencer']['price'] ?? null);
    }

    public function test_card_price_ignores_more_expensive_variant_promo(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(7000)],
        ]);
        $this->variant($this->target, 15000, 'GOR1-V');

        $this->assertSame(7000, $this->cardFor($this->target, 10000)['influencer']['price'] ?? null);
    }

    public function test_card_price_uses_hook_base_price(): void
    {
        $card = $this->cardFor($this->target, 20000);
        $expected = app(\Ingenius\Discounts\Services\ProductDiscountService::class)
            ->calculateFinalPrice(20000, ['product_id' => $this->target, 'product_class' => Product::class]);

        $this->assertSame(16000, $expected);
        $this->assertSame($expected, $card['influencer']['price'] ?? null);
    }

    public function test_bulk_warmed_listing_cache_includes_the_campaign(): void
    {
        $rows = collect($this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk()->json('data.data'));

        $this->assertSame(8000, $rows->firstWhere('id', $this->target)['influencer']['price'] ?? null);
        $cache = app(\Ingenius\Products\Services\ProductPriceCacheService::class);
        $this->assertSame(8000, $cache->getFinalPrice($this->target, Product::class), 'bulk-warmed final price with code');
        $this->assertGreaterThan(0, $cache->getStats()['bulk_operations']);
    }

    public function test_worst_case_preselection_with_variants(): void
    {
        $make = fn (string $sku) => Product::create([
            'name' => $sku, 'sku' => $sku, 'slug' => strtolower($sku), 'regular_price' => 500, 'sale_price' => 500,
            'visible' => true, 'handle_stock' => false, 'short_description' => 'x', 'description' => 'x', 'unit_of_measurement' => 'unit',
        ])->id;
        $inherits = $make('INH1');   // variant with sale_price null inherits 500: no saving
        $this->variant($inherits, null, 'INH1-V');
        $pricier = $make('PRI1');    // variant at 1500 > promo 1000: discounted
        $this->variant($pricier, 1500, 'PRI1-V');
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => null, 'metadata' => $this->promo(1000)],
        ]);

        $ids = app(\Ingenius\Influencers\Services\InfluencerProductService::class)->targetProductIds($this->campaign->fresh());
        sort($ids);

        $this->assertSame([$this->target, $this->inCategory, $this->other, $pricier], $ids);
    }

    private function variantId(int $productId, ?int $salePrice, string $sku): int
    {
        return \Ingenius\Products\Models\ProductVariant::create(['product_id' => $productId, 'sku' => $sku, 'sale_price' => $salePrice, 'handle_stock' => false])->id;
    }

    public function test_percentage_targeting_only_a_variant_gives_parent_card_no_label(): void
    {
        $variant = $this->variantId($this->target, null, 'GOR1-V');
        $this->retarget(['discount_type' => 'percentage', 'discount_value' => 20], [
            ['targetable_type' => \Ingenius\Products\Models\ProductVariant::class, 'targetable_id' => $variant],
        ]);

        $this->assertArrayNotHasKey('influencer', $this->cardFor($this->target, 10000));
        $detail = $this->detail($this->target);
        $this->assertArrayNotHasKey('influencer', $detail);
        $this->assertSame(10000, $detail['sale_price']);
    }

    public function test_promo_targeting_only_a_variant_gives_parent_card_no_label(): void
    {
        $variant = $this->variantId($this->target, null, 'GOR1-V');
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => \Ingenius\Products\Models\ProductVariant::class, 'targetable_id' => $variant, 'metadata' => $this->promo(6000)],
        ]);

        $this->assertArrayNotHasKey('influencer', $this->cardFor($this->target, 10000));
        $detail = $this->detail($this->target);
        $this->assertArrayNotHasKey('influencer', $detail);
        $this->assertSame(10000, $detail['sale_price']);
    }

    public function test_percentage_for_all_with_product_excludes_leaves_it_without_label(): void
    {
        $this->retarget(['discount_type' => 'percentage', 'discount_value' => 20], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->other, 'target_action' => 'excludes'],
        ]);

        $this->cardFor($this->other, 10000); // loads the code into the context
        $final = app(\Ingenius\Discounts\Services\ProductDiscountService::class)
            ->calculateFinalPrice(10000, ['product_id' => $this->other, 'product_class' => Product::class]);
        $this->assertSame(10000, $final, 'discounts respects excludes (7a81e4d)');

        $this->assertArrayNotHasKey('influencer', $this->cardFor($this->other, 10000));
        $this->assertSame(8000, $this->cardFor($this->target, 10000)['influencer']['price'] ?? null);
    }

    public function test_promo_card_with_hook_base_price_below_db_price(): void
    {
        $this->retarget(['discount_type' => 'promotional_price', 'discount_value' => 0], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->target, 'metadata' => $this->promo(7000)],
        ]);

        $card = $this->cardFor($this->target, 9000);
        $expected = app(\Ingenius\Discounts\Services\ProductDiscountService::class)
            ->calculateFinalPrice(9000, ['product_id' => $this->target, 'product_class' => Product::class]);

        $this->assertSame(7000, $expected);
        $this->assertSame($expected, $card['influencer']['price'] ?? null);
    }

    public function test_campaign_for_all_with_excludes_does_not_label_excluded_product_with_normal_offer(): void
    {
        $this->retarget(['discount_type' => 'percentage', 'discount_value' => 20], [
            ['targetable_type' => Product::class, 'targetable_id' => $this->other, 'target_action' => 'excludes'],
        ]);
        $normal = $this->makeCampaign(['name' => 'Normal', 'discount_value' => 10, 'requires_influencer_code' => false]);
        $normal->targets()->create(['targetable_type' => Product::class, 'targetable_id' => $this->other, 'target_action' => 'apply_to']);

        $listing = $this->getJson('/api/shop/products?influencer=ANANAV', ['X-Influencer-Code' => 'ANANAV'])->assertOk();
        $this->assertSame([$this->target, $this->inCategory], $this->listedIds($listing));

        $card = $this->cardFor($this->other, 10000);
        $this->assertArrayNotHasKey('influencer', $card);
        $this->assertSame(9000, app(\Ingenius\Discounts\Services\ProductDiscountService::class)
            ->calculateFinalPrice(10000, ['product_id' => $this->other, 'product_class' => Product::class]));

        $detail = $this->detail($this->other);
        $this->assertArrayNotHasKey('influencer', $detail);
        $this->assertSame(9000, $detail['sale_price']);
    }

    public function test_campaign_for_all_excluding_a_category_or_a_variant(): void
    {
        $variant = $this->variantId($this->target, null, 'GOR1-V');
        $this->retarget(['discount_type' => 'percentage', 'discount_value' => 20], [
            ['targetable_type' => Category::class, 'targetable_id' => $this->category->id, 'target_action' => 'excludes'],
            ['targetable_type' => \Ingenius\Products\Models\ProductVariant::class, 'targetable_id' => $variant, 'target_action' => 'excludes'],
        ]);

        // Category excluded -> its product out; excluding a variant does NOT exclude its parent.
        $this->assertSame([$this->target, $this->other], $this->filtered());
        $this->assertArrayNotHasKey('influencer', $this->cardFor($this->inCategory, 10000));
    }
}
