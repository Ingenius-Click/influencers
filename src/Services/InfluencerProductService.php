<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Database\Eloquent\Builder;
use Ingenius\Discounts\DataTransferObjects\DiscountContext;
use Ingenius\Discounts\Enums\DiscountType;
use Ingenius\Discounts\Enums\TargetAction;
use Ingenius\Discounts\Models\DiscountCampaign;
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

    /** @var array<int, array{own: array<int,int>, listed: array<int,bool>}|null> campaign id => targetSavings() map */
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
            $excluded = array_keys($this->excludedProductIds($campaign));

            return $excluded === [] ? $query : $query->whereNotIn($query->getModel()->getQualifiedKeyName(), $excluded);
        }

        return $query->whereIn($query->getModel()->getQualifiedKeyName(), $productIds);
    }

    /**
     * product.array.extend: adds `influencer` only with a valid code, when the product
     * itself is a target and discounts' real final price is below regular_price.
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

        // Label only for the product itself (not via its variants) when it is a target.
        if (! $this->isOwnTarget($codeModel->campaign, (int) $productId, $productClass)) {
            return $data;
        }

        // The shown price is ALWAYS discounts' real final price: the bulk-warmed cache
        // (listing, key with the code suffix) or calculateFinalPrice on the hook base_price.
        // With a valid code DEC-006 makes the influencer campaign exclusive on its targets.
        // Campaigns with max_units_per_order do not lower the final unit price (the capped
        // saving is a cart discount, P1): their real per-unit price up to the cap is the showcase.
        $campaign = $codeModel->campaign;
        $hasCap = $campaign->hasUnitCap();
        $cache = app(ProductPriceCacheService::class);
        $finalPrice = $hasCap
            ? ($cache->getShowcasePrice((int) $productId, $productClass)
                ?? app(ProductDiscountService::class)->calculateShowcasePrice((int) $basePrice, $hookContext))
            : ($cache->getFinalPrice((int) $productId, $productClass)
                ?? app(ProductDiscountService::class)->calculateFinalPrice((int) $basePrice, $hookContext));
        $regularPrice = (int) ($hookContext['regular_price'] ?? $basePrice);

        if ($finalPrice >= $regularPrice) {
            return $data;
        }

        $data['influencer'] = [
            'code' => $codeModel->code,
            'price' => $finalPrice,
            'regular_price' => $regularPrice,
            'message_key' => self::MESSAGE_KEY,
        ];

        if ($hasCap) {
            $data['influencer']['max_units'] = (int) $campaign->max_units_per_order;
        }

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

        return $savings === null ? null : array_keys($savings['listed']);
    }

    /**
     * Whether the product ITSELF gets a saving from the campaign (per-request map;
     * a variant-only target does not make its parent a target). null map = the
     * campaign covers every product; the final-price check then decides.
     */
    protected function isOwnTarget(DiscountCampaign $campaign, int $productId, string $productClass): bool
    {
        if ($productClass !== config('discounts.product_model')) {
            return false;
        }

        $map = $this->targetSavings($campaign);

        return $map === null
            ? ! isset($this->excludedProductIds($campaign)[$productId])
            : ($map['own'][$productId] ?? 0) > 0;
    }

    /** @var array<int, array<int, bool>> campaign id => excluded product ids */
    protected array $excludedCache = [];

    /**
     * Products excluded by `excludes` targets of a campaign for every product, memoized
     * per request: direct products and products of excluded categories (one query per
     * category). Decision: excluding a variant does NOT exclude its parent product
     * (the parent and its other variants keep the campaign).
     *
     * @return array<int, bool>
     */
    protected function excludedProductIds(DiscountCampaign $campaign): array
    {
        if (array_key_exists($campaign->id, $this->excludedCache)) {
            return $this->excludedCache[$campaign->id];
        }

        $productModel = config('discounts.product_model');
        $categoryModel = config('discounts.category_model');
        $excluded = [];

        foreach ($campaign->targets->where('target_action', TargetAction::EXCLUDES->value) as $target) {
            if ($target->targetable_type === $productModel && $target->targetable_id !== null) {
                $excluded[(int) $target->targetable_id] = true;
            } elseif ($target->targetable_type === $categoryModel && $target->targetable_id !== null) {
                foreach ($this->productsOfCategory((int) $target->targetable_id) as $id) {
                    $excluded[$id] = true;
                }
            }
        }

        return $this->excludedCache[$campaign->id] = $excluded;
    }

    /** @return int[] same rule as discounts' getProductsFromCategory */
    protected function productsOfCategory(int $categoryId): array
    {
        $productModel = config('discounts.product_model');
        $query = $productModel::query();
        if (method_exists($productModel, 'categories')) {
            $query->whereHas('categories', fn ($q) => $q->where('categories.id', $categoryId));
        } else {
            $query->where('category_id', $categoryId);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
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
     * @return array{own: array<int,int>, listed: array<int,bool>}|null own = saving of each
     *         product itself; listed = products discounted themselves or through a variant;
     *         null = every product (percentage/fixed without apply_to targets); then the
     *         `excludes` targets are resolved by excludedProductIds() (listing whereNotIn,
     *         no label on excluded products)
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
                return $this->targetsCache[$campaign->id] = ['own' => [], 'listed' => []];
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
                array_push($ids, ...$this->productsOfCategory((int) $target->targetable_id));
            }
        }

        if (! empty($variantIds)) {
            array_push($ids, ...$variantModel::query()->whereIn('id', $variantIds)->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * One call to the real applicator of the campaign over all items. Savings are kept
     * separately for products and variants (no max between them).
     *
     * @return array{own: array<int,int>, listed: array<int,bool>}
     */
    protected function campaignSavings(DiscountCampaign $campaign, array $items): array
    {
        $result = ['own' => [], 'listed' => []];
        $applicator = app(DiscountApplicatorFactory::class)->getApplicator($campaign->discount_type);

        if (! $applicator || empty($items)) {
            return $result;
        }

        $parents = [];
        foreach ($items as $item) {
            $parents[$item['productible_type'] . ':' . $item['productible_id']] = $item['parent_id'];
        }

        $context = DiscountContext::fromCart(
            cartTotal: array_sum(array_column($items, 'base_total_in_cents')),
            cartItems: $items,
        );
        $productModel = config('discounts.product_model');

        foreach ($applicator->apply($campaign, $context)->affectedItems as $affected) {
            $saved = (int) ($affected['discount_amount'] ?? 0);
            $parentId = $parents[$affected['productible_type'] . ':' . $affected['productible_id']] ?? null;
            if ($saved <= 0 || $parentId === null) {
                continue;
            }
            $result['listed'][$parentId] = true;
            if ($affected['productible_type'] === $productModel) {
                $result['own'][$parentId] = $saved;
            }
        }

        return $result;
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
