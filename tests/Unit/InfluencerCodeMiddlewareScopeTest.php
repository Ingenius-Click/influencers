<?php

namespace Ingenius\Influencers\Tests\Unit;

use Illuminate\Http\Request;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Http\Middleware\InfluencerCodeMiddleware;
use Ingenius\Influencers\Tests\Support\UsesTenantFeatures;
use Ingenius\Influencers\Tests\TestCase;

/** DEC-014: where the influencer code counts */
class InfluencerCodeMiddlewareScopeTest extends TestCase
{
    use UsesTenantFeatures;

    private function scopeFor(string $method, string $uri): string
    {
        $this->withTenantFeatures(['influencer-codes']);
        $request = Request::create($uri, $method, server: ['HTTP_X_INFLUENCER_CODE' => 'ananav']);
        $context = app(InfluencerContext::class);
        $scope = null;

        app(InfluencerCodeMiddleware::class)->handle($request, function () use ($context, &$scope) {
            $scope = $context->scope();

            return response('ok');
        });

        return $scope;
    }

    public static function cases(): array
    {
        return [
            'listado filtrado' => ['GET', '/api/shop/products?influencer=ANANAV', 'listing'],
            'listado otro código' => ['GET', '/api/shop/products?influencer=OTRO', 'none'],
            'listado general' => ['GET', '/api/shop/products', 'none'],
            'ficha' => ['GET', '/api/shop/products/5', 'detail'],
            'variaciones' => ['GET', '/api/shop/products/5/variations', 'detail'],
            'atributos (sin precios)' => ['GET', '/api/shop/products/5/attributes', 'none'],
            'best selling' => ['GET', '/api/shop/best-selling-products', 'none'],
            'carrito' => ['GET', '/api/cart', 'cart'],
            'añadir al carrito' => ['POST', '/api/cart/product/add', 'cart'],
            'small cart' => ['GET', '/api/small-cart', 'cart'],
            'checkout' => ['GET', '/api/checkout/settings', 'cart'],
            'crear pedido' => ['POST', '/api/orders', 'cart'],
            'ver pedido (admin)' => ['GET', '/api/orders/5', 'none'],
            'listar pedidos (admin)' => ['GET', '/api/orders', 'none'],
            'mis pedidos' => ['GET', '/api/orders/my-orders', 'none'],
            'cambiar estado' => ['PUT', '/api/orders/5/change-status', 'none'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_scope(string $method, string $uri, string $expected): void
    {
        $this->assertSame($expected, $this->scopeFor($method, $uri));
    }
}
