<?php

namespace Ingenius\Influencers\Tests\Feature\CartOrder;

use Illuminate\Support\Facades\DB;
use Ingenius\Core\Services\PackageHookManager;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCartCode;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Models\InfluencerOrderAttribution;
use Ingenius\Influencers\Tests\Support\TestUser;
use Ingenius\Influencers\Tests\Support\UsesTenantFeatures;
use Ingenius\Influencers\Tests\TestCase;
use Ingenius\Orders\Models\Order;
use Ingenius\Orders\Services\OrderExtensionManager;
use Ingenius\Products\Models\Product;
use Ingenius\Products\Providers\ProductsServiceProvider;
use Ingenius\ShopCart\Services\ShopCart;

/**
 * Real shopcart (sibling package, autoloaded only for tests) + real orders: cart code,
 * login hand-over and order attribution (REQ-005, REQ-006, REQ-008, P1).
 */
class CartOrderFlowTest extends TestCase
{
    use UsesTenantFeatures;

    private const FEATURES = [
        'influencer-codes', 'calculate-discounts', 'add-to-cart', 'get-cart', 'get-cart-items', 'create-order',
    ];

    private const SHOPCART_SRC = __DIR__ . '/../../../../shopcart/src/';

    private const GUEST = 'guest-token-1';

    private static bool $autoloadRegistered = false;

    private int $target;
    private DiscountCampaign $campaign;
    private InfluencerCode $code;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$autoloadRegistered || ! is_dir(self::SHOPCART_SRC)) {
            return;
        }

        self::$autoloadRegistered = true;
        spl_autoload_register(function (string $class) {
            $prefix = 'Ingenius\\ShopCart\\';
            if (str_starts_with($class, $prefix)) {
                $file = self::SHOPCART_SRC . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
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
            \Ingenius\Coins\Providers\CoinsServiceProvider::class,
            \Ingenius\ShopCart\Providers\ShopCartServiceProvider::class,
            \Ingenius\Orders\Providers\OrdersServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('media-library.media_model', \Spatie\MediaLibrary\MediaCollections\Models\Media::class);
        $app['config']->set('orders.use_shop_cart', true);
        $app['router']->aliasMiddleware('orders.require_registration', \Ingenius\Influencers\Tests\Support\PassThroughMiddleware::class);
    }

    protected function defineDatabaseMigrations()
    {
        parent::defineDatabaseMigrations();

        foreach ([
            __DIR__ . '/../../../../core/database/migrations/tenant/0001_01_01_000000_create_users_table.php',
            __DIR__ . '/../../../../core/database/migrations/tenant/2025_07_07_161858_create_sequences_table.php',
            __DIR__ . '/../../../vendor/ingenius/coins/database/migrations/tenant',
            __DIR__ . '/../../../../shopcart/database/migrations/tenant',
            __DIR__ . '/../../../../orders/database/migrations/tenant',
        ] as $path) {
            if (file_exists($path)) {
                $this->artisan('migrate', ['--path' => realpath($path), '--realpath' => true])->run();
            }
        }
    }

    protected function setUp(): void
    {
        if (! is_dir(self::SHOPCART_SRC)) {
            $this->markTestSkipped('shopcart package not found next to influencers');
        }

        parent::setUp();
        $this->withTenantFeatures(self::FEATURES);

        \Illuminate\Support\Facades\Schema::create('test_users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });
        DB::table('coins')->insert([
            'name' => 'Dollar', 'short_name' => 'USD', 'symbol' => '$', 'position' => 'front',
            'active' => true, 'main' => true, 'exchange_rate' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->target = Product::create([
            'name' => 'Gorra', 'sku' => 'GOR1', 'slug' => 'gor1', 'regular_price' => 10000, 'sale_price' => 10000,
            'visible' => true, 'handle_stock' => false, 'short_description' => 'x', 'description' => 'x', 'unit_of_measurement' => 'unit',
        ])->id;

        $this->campaign = $this->makeCampaign(['discount_type' => 'promotional_price', 'discount_value' => 0]);
        $this->campaign->targets()->create([
            'targetable_type' => Product::class, 'targetable_id' => $this->target,
            'target_action' => 'apply_to', 'metadata' => ['promo_price_cents' => 6000],
        ]);

        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);
        $this->code = InfluencerCode::create(['influencer_id' => $influencer->id, 'campaign_id' => $this->campaign->id, 'code' => 'ANANAV']);
    }

    /** ShopCart is a singleton that loads its items in the constructor: one per request, as in production. */
    private function cartCall(string $method, string $uri, array $data = [], array $headers = [])
    {
        $this->app->forgetInstance(ShopCart::class);

        return $this->json($method, $uri, $data, ['X-Guest-Token' => self::GUEST, ...$headers]);
    }

    private function addToCart(int $qty, bool $withCode = true)
    {
        return $this->cartCall('POST', '/api/cart/product/add', ['product_id' => $this->target, 'quantity' => $qty],
            $withCode ? ['X-Influencer-Code' => 'ANANAV'] : [])->assertOk();
    }

    private function placeOrder(array $headers = [])
    {
        return $this->cartCall('POST', '/api/orders', ['customer_name' => 'Eva', 'customer_email' => 'eva@example.com'], $headers);
    }

    /** REQ-005 CA-2: guest cart code is stored and moves to the user on login. */
    public function test_guest_code_is_stored_and_moves_to_user_on_login(): void
    {
        $this->addToCart(1);

        $row = InfluencerCartCode::query()->where('guest_token', self::GUEST)->first();
        $this->assertNotNull($row);
        $this->assertSame($this->code->id, (int) $row->influencer_code_id);

        $user = TestUser::create(['name' => 'Eva', 'email' => 'eva@example.com', 'password' => 'x']);
        $this->app->make(PackageHookManager::class)->execute('auth.login', null, [
            'user_id' => $user->id, 'user_class' => get_class($user), 'guest_token' => self::GUEST,
        ]);

        $this->assertSame(0, InfluencerCartCode::query()->where('guest_token', self::GUEST)->count());
        $moved = InfluencerCartCode::query()->where('owner_id', $user->id)->where('owner_type', get_class($user))->first();
        $this->assertNotNull($moved);
        $this->assertSame($this->code->id, (int) $moved->influencer_code_id);
    }

    /** On login the most recent row wins when the user already had one. */
    public function test_login_keeps_the_most_recent_row(): void
    {
        $user = TestUser::create(['name' => 'Eva', 'email' => 'eva@example.com', 'password' => 'x']);
        $older = InfluencerCode::create(['influencer_id' => $this->code->influencer_id, 'campaign_id' => $this->makeCampaign(['name' => 'Otra'])->id, 'code' => 'ANAOTR']);
        InfluencerCartCode::create(['owner_type' => get_class($user), 'owner_id' => $user->id, 'influencer_code_id' => $older->id, 'campaign_id' => $older->campaign_id])
            ->forceFill(['updated_at' => now()->subHour()])->save();

        $this->addToCart(1);

        $this->app->make(PackageHookManager::class)->execute('auth.login', null, [
            'user_id' => $user->id, 'user_class' => get_class($user), 'guest_token' => self::GUEST,
        ]);

        $rows = InfluencerCartCode::query()->get();
        $this->assertCount(1, $rows);
        $this->assertSame($this->code->id, (int) $rows[0]->influencer_code_id);
        $this->assertSame($user->id, (int) $rows[0]->owner_id);
    }

    /** REQ-005 CA-1: cart reloaded without the header keeps the exclusive price (cart fallback). */
    public function test_cart_without_header_keeps_exclusive_price(): void
    {
        $this->addToCart(1);

        $item = $this->cartCall('GET', '/api/cart')->assertOk()->json('data.items.0');

        $this->assertSame(6000, (int) $item['productible']['sale_price']);
    }

    /** Without any stored code the cart shows the normal price (no leak). */
    public function test_cart_without_code_has_normal_price(): void
    {
        $this->addToCart(1, withCode: false);

        $item = $this->cartCall('GET', '/api/cart')->assertOk()->json('data.items.0');

        $this->assertSame(10000, (int) $item['productible']['sale_price']);
        $this->assertSame(0, InfluencerCartCode::query()->count());
    }

    /** REQ-006: order with a valid code is attributed and toArray() carries `influencer`. */
    public function test_order_with_valid_code_is_attributed(): void
    {
        $this->addToCart(1);

        $response = $this->placeOrder()->assertOk();

        $order = Order::query()->firstOrFail();
        $attribution = InfluencerOrderAttribution::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($attribution);
        $this->assertSame($this->code->id, (int) $attribution->influencer_code_id);
        $this->assertSame('ANANAV', $attribution->code);
        $this->assertSame(1, (int) $attribution->units);
        $this->assertSame(4000, (int) $attribution->discount_total_cents);

        $array = $this->app->make(OrderExtensionManager::class)->extendOrderArray($order, $order->toArray());
        $this->assertSame(['code' => 'ANANAV', 'influencer_alias' => 'ana', 'campaign_name' => 'Navidad'], $array['influencer']);

        $this->assertNull($response->json('data.extension_results.results.InfluencerAttribution.influencer_warning'));
        // The cart code is forgotten once the order exists.
        $this->assertSame(0, InfluencerCartCode::query()->count());
    }

    /** REQ-008 CA-1: campaign expired between cart and order → normal price, warning, no attribution. */
    public function test_expired_campaign_gives_normal_price_and_warning(): void
    {
        $this->addToCart(1);
        $this->campaign->update(['end_date' => now()->subMinute()]);

        $response = $this->placeOrder()->assertOk();

        $order = Order::query()->firstOrFail();
        $this->assertSame(10000, (int) $order->items_subtotal);
        $this->assertSame(0, InfluencerOrderAttribution::query()->count());
        $this->assertSame(
            ['code' => 'ANANAV', 'reason' => 'campaign_expired'],
            $response->json('data.extension_results.results.InfluencerAttribution.influencer_warning')
        );
    }

    /** P1: max_units_per_order=2 with qty 3 → 2 units at 6000 + 1 at 10000 = 22000 paid; 2 units attributed. */
    public function test_units_are_capped_by_max_units_per_order(): void
    {
        $this->campaign->update(['max_units_per_order' => 2]);
        $this->addToCart(3);

        $cart = $this->cartCall('GET', '/api/cart')->assertOk()->json('data');
        $this->assertSame(22000, (int) round($cart['total']));

        $this->placeOrder()->assertOk();

        $this->assertSame(22000, (int) Order::query()->value('total_amount'));
        $attribution = InfluencerOrderAttribution::query()->firstOrFail();
        $this->assertSame(2, (int) $attribution->units);
        $this->assertSame(8000, (int) $attribution->discount_total_cents);
    }

    /** Percentage + cap, within the cap: qty 2, cap 2, 40% → 12000; attributed with 2 units. */
    public function test_percentage_with_cap_is_attributed(): void
    {
        $this->campaign->update(['discount_type' => 'percentage', 'discount_value' => 40, 'max_units_per_order' => 2]);
        $this->addToCart(2);

        $this->placeOrder()->assertOk();

        $this->assertSame(12000, (int) Order::query()->value('total_amount'));
        $attribution = InfluencerOrderAttribution::query()->firstOrFail();
        $this->assertSame(2, (int) $attribution->units);
        $this->assertSame(8000, (int) $attribution->discount_total_cents);
    }

    /** Percentage + cap over the cap: qty 3, cap 2, 40% → 2×6000 + 10000 = 22000; 2 units attributed. */
    public function test_percentage_cap_limits_discounted_units(): void
    {
        $this->campaign->update(['discount_type' => 'percentage', 'discount_value' => 40, 'max_units_per_order' => 2]);
        $this->addToCart(3);

        $this->assertSame(22000, (int) round($this->cartCall('GET', '/api/cart')->assertOk()->json('data.total')));
        $this->placeOrder()->assertOk();

        $this->assertSame(22000, (int) Order::query()->value('total_amount'));
        $attribution = InfluencerOrderAttribution::query()->firstOrFail();
        $this->assertSame(2, (int) $attribution->units);
        $this->assertSame(8000, (int) $attribution->discount_total_cents);
    }

    /** Fixed amount + cap over the cap: qty 3, cap 2, 1500 off per unit → 30000 - 3000 = 27000; 2 units attributed. */
    public function test_fixed_amount_cap_limits_discounted_units(): void
    {
        $this->campaign->update(['discount_type' => 'fixed_amount', 'discount_value' => 1500, 'max_units_per_order' => 2]);
        $this->addToCart(3);

        $this->placeOrder()->assertOk();

        $this->assertSame(27000, (int) Order::query()->value('total_amount'));
        $attribution = InfluencerOrderAttribution::query()->firstOrFail();
        $this->assertSame(2, (int) $attribution->units);
        $this->assertSame(3000, (int) $attribution->discount_total_cents);
    }

    /** P1 within the cap: qty 2, cap 2 → 12000. */
    public function test_quantity_within_cap_pays_promo_for_all_units(): void
    {
        $this->campaign->update(['max_units_per_order' => 2]);
        $this->addToCart(2);

        $this->assertSame(12000, (int) round($this->cartCall('GET', '/api/cart')->assertOk()->json('data.total')));

        $this->placeOrder()->assertOk();

        $this->assertSame(12000, (int) Order::query()->value('total_amount'));
        $attribution = InfluencerOrderAttribution::query()->firstOrFail();
        $this->assertSame(2, (int) $attribution->units);
        $this->assertSame(8000, (int) $attribution->discount_total_cents);
    }

    /** A cart with the code already stored does not rewrite the row on every cart request. */
    public function test_remember_does_not_rewrite_the_same_code(): void
    {
        $this->addToCart(1);
        $row = InfluencerCartCode::query()->firstOrFail();
        $row->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        $stamp = $row->fresh()->updated_at->toDateTimeString();

        $this->cartCall('GET', '/api/cart', [], ['X-Influencer-Code' => 'ANANAV'])->assertOk();

        $this->assertSame($stamp, InfluencerCartCode::query()->firstOrFail()->updated_at->toDateTimeString());
    }

    /** influencer_code_id is only validated on the manual invoice (S05), not on the storefront order. */
    public function test_influencer_code_id_rule_only_on_manual_invoice(): void
    {
        $extension = new \Ingenius\Influencers\Extensions\InfluencerOrderExtension();

        $this->assertSame([], $extension->getValidationRules(\Illuminate\Http\Request::create('/api/orders', 'POST')));
        $manual = new \Ingenius\Orders\Http\Requests\CreateManualInvoiceRequest($this->app->make(OrderExtensionManager::class));
        $this->assertArrayHasKey('influencer_code_id', $extension->getValidationRules($manual));
    }

    /**
     * REQ-009: manual invoice with influencer_code_id → attribution is_manual=true, the price
     * override is kept (product_price_overrides rules) and the order shows in the report (REQ-007).
     */
    public function test_manual_invoice_with_code_is_attributed_and_reported(): void
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = [\Ingenius\Orders\Constants\InvoicePermissions::INVOICE_CREATE_MANUAL, 'influencers.report.view'];
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/invoices/manual', [
            'customer_name' => 'Eva', 'customer_email' => 'eva@example.com', 'payment_date' => now()->toDateString(),
            'products' => [['productible_id' => $this->target, 'quantity' => 3]],
            'product_price_overrides' => [$this->target => 5000],
            'influencer_code_id' => $this->code->id,
        ])->assertOk();

        $order = Order::query()->firstOrFail();
        $this->assertSame(15000, (int) $order->total_amount);

        $attribution = InfluencerOrderAttribution::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertTrue($attribution->is_manual);
        $this->assertSame($this->code->id, (int) $attribution->influencer_code_id);
        $this->assertSame(3, (int) $attribution->units);
        $this->assertSame(0, (int) $attribution->discount_total_cents);

        $this->getJson('/api/influencers/report?from=' . now()->subDay()->toDateString() . '&to=' . now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.0.sales_orders', 1)
            ->assertJsonPath('data.0.sales_units', 3)
            ->assertJsonPath('data.0.sales_amount_cents', 15000);
    }

    /** REQ-009: a manual invoice without influencer_code_id is not attributed (no header/cart fallback). */
    public function test_manual_invoice_without_code_is_not_attributed(): void
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = [\Ingenius\Orders\Constants\InvoicePermissions::INVOICE_CREATE_MANUAL];
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/invoices/manual', [
            'customer_name' => 'Eva', 'customer_email' => 'eva@example.com', 'payment_date' => now()->toDateString(),
            'products' => [['productible_id' => $this->target, 'quantity' => 1]],
        ], ['X-Influencer-Code' => 'ANANAV'])->assertOk();

        $this->assertSame(0, InfluencerOrderAttribution::query()->count());
    }

    /** REQ-009: a code whose influencer is soft-deleted is rejected (422). */
    public function test_manual_invoice_rejects_code_of_deleted_influencer(): void
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = [\Ingenius\Orders\Constants\InvoicePermissions::INVOICE_CREATE_MANUAL];
        $this->actingAs($user, 'sanctum');
        Influencer::query()->whereKey($this->code->influencer_id)->first()->delete();

        $this->postJson('/api/invoices/manual', [
            'customer_name' => 'Eva', 'customer_email' => 'eva@example.com', 'payment_date' => now()->toDateString(),
            'products' => [['productible_id' => $this->target, 'quantity' => 1]],
            'influencer_code_id' => $this->code->id,
        ])->assertStatus(422)->assertJsonValidationErrors('influencer_code_id');

        $this->assertSame(0, Order::query()->count());
    }

    private function manualInvoice(array $extra = [])
    {
        $user = new TestUser(['id' => 1, 'name' => 'Admin', 'email' => 'a@a.test']);
        $user->permissions = [\Ingenius\Orders\Constants\InvoicePermissions::INVOICE_CREATE_MANUAL];
        $this->actingAs($user, 'sanctum');

        return $this->postJson('/api/invoices/manual', [
            'customer_name' => 'Eva', 'customer_email' => 'eva@example.com', 'payment_date' => now()->toDateString(),
            'products' => [['productible_id' => $this->target, 'quantity' => 1]],
            'influencer_code_id' => $this->code->id,
            ...$extra,
        ]);
    }

    /** REQ-009: an inactive code is rejected (422). */
    public function test_manual_invoice_rejects_inactive_code(): void
    {
        $this->code->update(['status' => 'inactive']);

        $this->manualInvoice()->assertStatus(422)->assertJsonValidationErrors('influencer_code_id');
        $this->assertSame(0, Order::query()->count());
    }

    /** REQ-009: an active code of a finished campaign is allowed (late invoices). */
    public function test_manual_invoice_allows_finished_campaign(): void
    {
        $this->campaign->update(['start_date' => now()->subDays(10), 'end_date' => now()->subDay()]);

        $this->manualInvoice()->assertOk();

        $attribution = InfluencerOrderAttribution::query()->firstOrFail();
        $this->assertTrue($attribution->is_manual);
        $this->assertSame($this->code->id, (int) $attribution->influencer_code_id);
    }

    /** A failing order transaction leaves no attribution behind. */
    public function test_failed_transaction_leaves_no_attribution(): void
    {
        $this->addToCart(1);

        $this->app->make(OrderExtensionManager::class)->register(new class extends \Ingenius\Orders\Extensions\BaseOrderExtension {
            public function processOrder(Order $order, array $validatedData, array &$context): array
            {
                throw new \RuntimeException('boom');
            }

            public function getPriority(): int
            {
                return 99;
            }
        });

        $this->placeOrder()->assertStatus(500);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, InfluencerOrderAttribution::query()->count());
        $this->assertSame(1, InfluencerCartCode::query()->count());
    }

    /** Completes S02: a code with attributions cannot be deleted. */
    public function test_code_with_attributions_cannot_be_deleted(): void
    {
        $this->addToCart(1);
        $this->placeOrder()->assertOk();

        $admin = TestUser::create(['name' => 'Adm', 'email' => 'adm@example.com', 'password' => 'x']);
        $admin->permissions = ['influencers.edit'];

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/influencers/{$this->code->influencer_id}/codes/{$this->code->id}")
            ->assertStatus(422);

        $this->assertNotNull(InfluencerCode::find($this->code->id));
    }
}
