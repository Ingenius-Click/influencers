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
        $saved = $this->campaignSavings($codeModel->campaign, [$this->item((int) $productId, $productClass, $basePrice)]);

        if (($saved[(int) $productId] ?? 0) <= 0) {
            return $data;
        }

        $campaignPrice = $basePrice - $saved[(int) $productId];
        $finalPrice = app(ProductDiscountService::class)->calculateFinalPrice($basePrice, $hookContext);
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

    public function isTarget(DiscountCampaign $campaign, int $productId): bool
    {
        $ids = $this->targetProductIds($campaign);

        return $ids === null || in_array($productId, $ids, true);
    }

    /**
     * Single resolution of "products this campaign discounts" (listing filter):
     * the candidates come from the targets and the REAL discounts applicator
     * decides; a product is a target only if it gets amountSaved > 0.
     * null = every product (percentage/fixed campaign without apply_to targets).
     *
     * @return int[]|null
     */
    public function targetProductIds(DiscountCampaign $campaign): ?array
    {
        if (array_key_exists($campaign->id, $this->targetsCache)) {
            return $this->targetsCache[$campaign->id];
        }

        $productModel = config('discounts.product_model');
        $applyTo = $campaign->targets->where('target_action', TargetAction::APPLY_TO->value);

        if ($campaign->discount_type === DiscountType::PROMOTIONAL_PRICE->value) {
            // Without a promo price a target gives nothing; without targets, no product.
            $applyTo = $applyTo->filter(fn ($t) => isset($t->metadata['promo_price_cents']));
            if ($applyTo->isEmpty()) {
                return $this->targetsCache[$campaign->id] = [];
            }
        } elseif ($applyTo->isEmpty()) {
            return $this->targetsCache[$campaign->id] = null;
        }

        $candidates = $this->candidateProductIds($applyTo);

        if ($candidates === null) {
            if ($campaign->discount_type !== DiscountType::PROMOTIONAL_PRICE->value) {
                return $this->targetsCache[$campaign->id] = null;
            }
            $candidates = $productModel::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $items = [];
        foreach ($productModel::query()->whereIn('id', $candidates)->get() as $product) {
            $items[] = $this->item((int) $product->id, $productModel, $this->priceOf($product));
            foreach ($this->variantsOf($product) as $variant) {
                $items[] = $this->item((int) $variant->id, get_class($variant), $this->priceOf($variant), (int) $product->id);
            }
        }

        $saved = $this->campaignSavings($campaign, $items);

        return $this->targetsCache[$campaign->id] = array_values(array_keys(array_filter($saved, fn ($amount) => $amount > 0)));
    }

    /** Product ids named by apply_to targets; null = every product. */
    protected function candidateProductIds($targets): ?array
    {
        $productModel = config('discounts.product_model');
        $categoryModel = config('discounts.category_model');
        $variantModel = config('discounts.variant_model');
        $ids = [];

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
                $parent = $variantModel::query()->whereKey($target->targetable_id)->value('product_id');
                if ($parent) {
                    $ids[] = (int) $parent;
                }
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

        return array_values(array_unique($ids));
    }

    /**
     * Savings per PRODUCT id given by the real applicator of the campaign
     * (a product counts if it or any of its variants is discounted).
     *
     * @return array<int, int>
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
            if ($productId !== null) {
                $saved[$productId] = max($saved[$productId] ?? 0, (int) ($affected['discount_amount'] ?? 0));
            }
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

    protected function variantsOf($product): iterable
    {
        return method_exists($product, 'variants') ? $product->variants()->get() : [];
    }
}
