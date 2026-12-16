<?php

namespace Ingenius\Influencers\Tests\Unit;

use Ingenius\Core\Services\PackageHookManager;
use Ingenius\Influencers\Tests\TestCase;
use Ingenius\Products\Services\ProductPriceCacheService;

/** RISK-003 · products ProductPriceCacheService (covered here: products has no installable suite) */
class ProductPriceCacheKeyTest extends TestCase
{
    private function cache(PackageHookManager $hooks): ProductPriceCacheService
    {
        return new ProductPriceCacheService($hooks);
    }

    public function test_key_is_unchanged_without_the_hook(): void
    {
        $cache = $this->cache(new PackageHookManager());
        $cache->setFinalPrice(7, 'App\\Product', 900);
        $cache->setShowcasePrice(7, 'App\\Product', 950);

        $this->assertSame(900, $cache->getFinalPrice(7, 'App\\Product'));
        $this->assertSame(950, $cache->getShowcasePrice(7, 'App\\Product'));
        $this->assertTrue($cache->hasCachedPrices(7, 'App\\Product'));

        $stats = $cache->getStats();
        $this->assertSame(1, $stats['total_products_cached']);
    }

    public function test_bulk_warm_uses_the_plain_key_without_the_hook(): void
    {
        $hooks = new PackageHookManager();
        $hooks->register('product.bulk.prices', fn () => ['App\\Product:7' => ['final' => 800, 'showcase' => 850]]);
        $cache = $this->cache($hooks);

        $cache->warmBulkPrices([(object) ['id' => 7, 'sale_price' => 1000, 'regular_price' => 1000]]);

        // stdClass is the product class here
        $this->assertNull($cache->getFinalPrice(7, 'stdClass'));
        $this->assertSame(800, $cache->getFinalPrice(7, 'App\\Product'));
    }

    public function test_context_key_separates_prices_by_code(): void
    {
        $code = 'ANANAV';
        $hooks = new PackageHookManager();
        $hooks->register('product.price_cache.context_key', function (string $suffix) use (&$code) {
            return $code ? $suffix . '|ic:' . $code : $suffix;
        });
        $cache = $this->cache($hooks);

        $cache->setFinalPrice(7, 'App\\Product', 800);
        $cache->setShowcasePrice(7, 'App\\Product', 800);

        $code = null;
        $this->assertNull($cache->getFinalPrice(7, 'App\\Product'));
        $this->assertNull($cache->getShowcasePrice(7, 'App\\Product'));
        $this->assertFalse($cache->hasCachedPrices(7, 'App\\Product'));

        $code = 'ANANAV';
        $this->assertSame(800, $cache->getFinalPrice(7, 'App\\Product'));
    }
}
