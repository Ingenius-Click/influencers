<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Database\Eloquent\Builder;
use Ingenius\Discounts\DataTransferObjects\DiscountContext;
use Ingenius\Discounts\Enums\DiscountType;
use Ingenius\Discounts\Enums\TargetAction;
use Ingenius\Discounts\Models\DiscountCampaign;
use Ingenius\Discounts\Models\DiscountTarget;
use Ingenius\Discounts\Services\DiscountApplicatorFactory;
use Ingenius\Discounts\Services\ProductDiscountService;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Products\Services\ProductPriceCacheService;

/**
 * Hook handlers that expose the influencer campaign to the storefront
 * (CONTRATOS §2: products.query.influencer, product.array.extend, product.price_cache.context_key).
 */
class InfluencerProductService
{
    public const MESSAGE_KEY = 'influencer.exclusive_price';

    /** @var array<int, int[]|null> campaign id => product ids (null = every product) */
    protected array $targetsCache = [];

    public function __construct(
        protected InfluencerContext $context,
    ) {}

    /** products.query.influencer: restrict the listing to the campaign targets if the code is valid. */
    public function filterQuery(Builder $query, array $hookContext = []): Builder
    {
        $campaign = $this->context->codeModel()?->campaign;

        if (! $campaign) {
            return $query;
        }

        $productIds = $this->targetProductIds($campaign);

        if ($productIds === null) {
            return $query;
        }

        return $query->whereIn($query->getModel()->getQualifiedKeyName(), $productIds);
    }

    /**
     * product.array.extend: adds `influencer` only with a valid code, when the influencer
     * campaign really discounts this product and that is the final price (DEC-006).
     */
    public function extendProductArray(array $data, array $hookContext): array
    {
        $codeModel = $this->context->codeModel();
        $productId = $hookContext['product_id'] ?? null;
        $productClass = $hookContext['product_class'] ?? null;
        $basePrice = $hookContext['base_price'] ?? null;

        if (! $codeModel || ! $productId || ! $productClass || $basePrice === null) {
            return $data;
        }

        $basePrice = (int) $basePrice;
        $saved = $this->savingsFor($codeModel->campaign, (int) $productId, $productClass, $basePrice);

        if ($saved <= 0) {
            return $data;
        }

        $campaignPrice = $basePrice - $saved;
        // Listings warm the price cache in bulk (one query set); detail falls back to discounts.
        $finalPrice = app(ProductPriceCacheService::class)->getFinalPrice((int) $productId, $productClass)
            ?? app(ProductDiscountService::class)->calculateFinalPrice($basePrice, $hookContext);
        $regularPrice = (int) ($hookContext['regular_price'] ?? $basePrice);

        // Only state a price discounts will really charge.
        if ($finalPrice !== $campaignPrice || $finalPrice >= $regularPrice) {
            return $data;
        }

        $data['influencer'] = [
            'code' => $codeModel->code,
            'price' => $finalPrice,
            'regular_price' => $regularPrice,
            'message_key' => self::MESSAGE_KEY,
        ];

        return $data;
    }

    /** product.price_cache.context_key: separate cached prices per influencer code (RISK-003). */
    public function priceCacheSuffix(string $suffix): string
    {
        $code = $this->context->codeModel()?->code;

        return $code === null ? $suffix : $suffix . '|ic:' . $code;
    }

    /**
     * Products this campaign discounts (listing filter). null = every product
     * (percentage/fixed campaign without apply_to targets).
     *
     * @return int[]|null
     */
    public function targetProductIds(DiscountCampaign $campaign): ?array
    {
        $savings = $this->targetSavings($campaign);

        return $savings === null ? null : array_keys(array_filter($savings, fn ($entry) => $entry['saved'] > 0));
    }

    /**
     * Saving of the campaign on the card's own base_price (hook value, in memory).
     * The per-request map built by targetSavings() only decides WHETHER the product
     * is a target; the amount is computed by the real applicator on a copy of the
     * campaign whose targets are in memory (no queries per card):
     * - percentage/fixed: no targets = applies to this item;
     * - promotional_price: one product target with the promo price the real
     *   applicator matched for this product.
     */
    protected function savingsFor(DiscountCampaign $campaign, int $productId, string $productClass, int $basePrice): int
    {
        if ($productClass !== config('discounts.product_model')) {
            return 0;
        }

        $map = $this->targetSavings($campaign);
        $entry = $map === null ? null : ($map[$productId] ?? null);

        if ($map !== null && ($entry === null || $entry['saved'] <= 0)) {
            return 0;
        }

        $copy = $campaign->replicate();
        $copy->id = $campaign->id;
        $targets = collect();

        if ($campaign->discount_type === DiscountType::PROMOTIONAL_PRICE->value) {
            if (($entry['promo'] ?? null) === null) {
                return 0;
            }
            $targets->push(new DiscountTarget([
                'targetable_type' => $productClass,
                'targetable_id' => $productId,
                'target_action' => TargetAction::APPLY_TO->value,
                'metadata' => ['promo_price_cents' => $entry['promo']],
            ]));
        }

        $copy->setRelation('targets', $targets);

        return $this->campaignSavings($copy, [$this->item($productId, $productClass, $basePrice)])[$productId]['saved'] ?? 0;
    }

    /**
     * Single resolution of "products this campaign discounts", memoized per request:
     * candidates come from the apply_to targets (one query per target kind, variants
     * eager loaded) and ONE call to the real discounts applicator over all of them
     * decides; a product counts only with amountSaved > 0.
     *
     * Worst case (promotional_price target for every product): the candidates are
     * pre-filtered in SQL to products whose price, or any variant price, is above the
     * lowest promo price; the others can never get a saving. The applicator still
     * has the last word (excludes, per-target prices).
     *
     * @return array<int, array{saved:int, promo:?int}>|null product id => best saving among the
     *         product and its variants (target decision only) and the promo price matched for the
     *         product itself or, failing that, its variants; null = every product
     */
    protected function targetSavings(DiscountCampaign $campaign): ?array
    {
        if (array_key_exists($campaign->id, $this->targetsCache)) {
            return $this->targetsCache[$campaign->id];
        }

        $productModel = config('discounts.product_model');
        $isPromo = $campaign->discount_type === DiscountType::PROMOTIONAL_PRICE->value;
        $applyTo = $campaign->targets->where('target_action', TargetAction::APPLY_TO->value);

        if ($isPromo) {
            // Without a promo price a target gives nothing; without targets, no product.
            $applyTo = $applyTo->filter(fn ($t) => isset($t->metadata['promo_price_cents']));
            if ($applyTo->isEmpty()) {
                return $this->targetsCache[$campaign->id] = [];
            }
        } elseif ($applyTo->isEmpty()) {
            return $this->targetsCache[$campaign->id] = null;
        }

        $candidates = $this->candidateProductIds($applyTo);

        if ($candidates === null && ! $isPromo) {
            return $this->targetsCache[$campaign->id] = null;
        }

        $query = $productModel::query();
        if ($candidates !== null) {
            $query->whereIn('id', $candidates);
        } else {
            $minPromo = (int) $applyTo->min(fn ($t) => (int) $t->metadata['promo_price_cents']);
            $query->where(function ($q) use ($minPromo, $productModel) {
                $q->where('sale_price', '>', $minPromo);
                if (method_exists($productModel, 'variants')) {
                    $q->orWhereHas('variants', fn ($v) => $v->where(fn ($p) => $p->whereNull('sale_price')->orWhere('sale_price', '>', $minPromo)));
                }
            });
        }

        $hasVariants = method_exists($productModel, 'variants');
        $items = [];
        foreach ($query->when($hasVariants, fn ($q) => $q->with('variants'))->get() as $product) {
            $items[] = $this->item((int) $product->id, $productModel, $this->priceOf($product));
            foreach ($hasVariants ? $product->variants : [] as $variant) {
                $variant->setRelation('product', $product);
                $items[] = $this->item((int) $variant->id, get_class($variant), $this->priceOf($variant), (int) $product->id);
            }
        }

        return $this->targetsCache[$campaign->id] = $this->campaignSavings($campaign, $items);
    }

    /** Product ids named by apply_to targets; null = every product. */
    protected function candidateProductIds($targets): ?array
    {
        $productModel = config('discounts.product_model');
        $categoryModel = config('discounts.category_model');
        $variantModel = config('discounts.variant_model');
        $ids = [];
        $variantIds = [];

        foreach ($targets as $target) {
            if ($target->targetable_type === $productModel) {
                if ($target->targetable_id === null) {
                    return null;
                }
                $ids[] = (int) $target->targetable_id;
            } elseif ($target->targetable_type === $variantModel && class_exists($variantModel)) {
                if ($target->targetable_id === null) {
                    return null;
                }
                $variantIds[] = $target->targetable_id;
            } elseif ($target->targetable_type === $categoryModel && $target->targetable_id !== null) {
                $query = $productModel::query();
                if (method_exists($productModel, 'categories')) {
                    $query->whereHas('categories', fn ($q) => $q->where('categories.id', $target->targetable_id));
                } else {
                    $query->where('category_id', $target->targetable_id);
                }
                array_push($ids, ...$query->pluck('id')->map(fn ($id) => (int) $id)->all());
            }
        }

        if (! empty($variantIds)) {
            array_push($ids, ...$variantModel::query()->whereIn('id', $variantIds)->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * Per PRODUCT id, given by the real applicator of the campaign: the best saving
     * among the product and its variants, and the promo price matched (product first).
     *
     * @return array<int, array{saved:int, promo:?int}>
     */
    protected function campaignSavings(DiscountCampaign $campaign, array $items): array
    {
        $applicator = app(DiscountApplicatorFactory::class)->getApplicator($campaign->discount_type);

        if (! $applicator || empty($items)) {
            return [];
        }

        $parents = [];
        foreach ($items as $item) {
            $parents[$item['productible_type'] . ':' . $item['productible_id']] = $item['parent_id'];
        }

        $context = DiscountContext::fromCart(
            cartTotal: array_sum(array_column($items, 'base_total_in_cents')),
            cartItems: $items,
        );

        $saved = [];
        foreach ($applicator->apply($campaign, $context)->affectedItems as $affected) {
            $productId = $parents[$affected['productible_type'] . ':' . $affected['productible_id']] ?? null;
            if ($productId === null) {
                continue;
            }
            $entry = $saved[$productId] ?? ['saved' => 0, 'promo' => null];
            $entry['saved'] = max($entry['saved'], (int) ($affected['discount_amount'] ?? 0));
            if (isset($affected['promo_price_cents']) && ($entry['promo'] === null || $affected['productible_id'] == $productId && $affected['productible_type'] === config('discounts.product_model'))) {
                $entry['promo'] = (int) $affected['promo_price_cents'];
            }
            $saved[$productId] = $entry;
        }

        return $saved;
    }

    protected function item(int $id, string $class, int $price, ?int $parentId = null): array
    {
        return [
            'productible_id' => $id,
            'productible_type' => $class,
            'quantity' => 1,
            'base_price_per_unit_in_cents' => $price,
            'base_total_in_cents' => $price,
            'parent_id' => $parentId ?? $id,
        ];
    }

    protected function priceOf($productible): int
    {
        return (int) (method_exists($productible, 'getEffectiveSalePrice') ? $productible->getEffectiveSalePrice() : $productible->sale_price);
    }

}
