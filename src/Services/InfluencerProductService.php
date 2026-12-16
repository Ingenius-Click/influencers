<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Database\Eloquent\Builder;
use Ingenius\Discounts\Models\DiscountCampaign;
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

    /** product.array.extend: adds `influencer` only with a valid code and a target product. */
    public function extendProductArray(array $data, array $hookContext): array
    {
        $codeModel = $this->context->codeModel();
        $productId = $hookContext['product_id'] ?? null;
        $productClass = $hookContext['product_class'] ?? null;
        $basePrice = $hookContext['base_price'] ?? null;

        if (! $codeModel || ! $productId || ! $productClass || $basePrice === null) {
            return $data;
        }

        if ($productClass !== config('discounts.product_model') || ! $this->isTarget($codeModel->campaign, (int) $productId)) {
            return $data;
        }

        $data['influencer'] = [
            'code' => $codeModel->code,
            'price' => app(ProductDiscountService::class)->calculateFinalPrice((int) $basePrice, $hookContext),
            'regular_price' => (int) ($hookContext['regular_price'] ?? $basePrice),
            'message_key' => self::MESSAGE_KEY,
        ];

        return $data;
    }

    /** product.price_cache.context_key: separate cached prices per influencer code (RISK-003). */
    public function priceCacheSuffix(string $suffix): string
    {
        $code = $this->context->code();

        return $code === null ? $suffix : $suffix . '|ic:' . $code;
    }

    public function isTarget(DiscountCampaign $campaign, int $productId): bool
    {
        $ids = $this->targetProductIds($campaign);

        return $ids === null || in_array($productId, $ids, true);
    }

    /**
     * Product ids targeted by the campaign (apply_to): direct products, parents of
     * targeted variants and products of targeted categories, as discounts'
     * applicators do (getEligibleItems). null = the campaign applies to every product.
     *
     * @return int[]|null
     */
    public function targetProductIds(DiscountCampaign $campaign): ?array
    {
        if (array_key_exists($campaign->id, $this->targetsCache)) {
            return $this->targetsCache[$campaign->id];
        }

        $targets = $campaign->targets()->where('target_action', 'apply_to')->get();

        if ($targets->isEmpty()) {
            return $this->targetsCache[$campaign->id] = null;
        }

        $productModel = config('discounts.product_model');
        $categoryModel = config('discounts.category_model');
        $variantModel = config('discounts.variant_model');
        $ids = [];

        foreach ($targets as $target) {
            if ($target->targetable_type === $productModel) {
                if ($target->targetable_id === null) {
                    return $this->targetsCache[$campaign->id] = null;
                }
                $ids[] = (int) $target->targetable_id;
            } elseif ($target->targetable_type === $variantModel && $target->targetable_id !== null && class_exists($variantModel)) {
                $parent = $variantModel::query()->whereKey($target->targetable_id)->value('product_id');
                if ($parent) {
                    $ids[] = (int) $parent;
                }
            } elseif ($target->targetable_type === $categoryModel && $target->targetable_id !== null && class_exists($productModel)) {
                $query = $productModel::query();
                if (method_exists($productModel, 'categories')) {
                    $query->whereHas('categories', fn ($q) => $q->where('categories.id', $target->targetable_id));
                } else {
                    $query->where('category_id', $target->targetable_id);
                }
                array_push($ids, ...$query->pluck('id')->map(fn ($id) => (int) $id)->all());
            }
        }

        return $this->targetsCache[$campaign->id] = array_values(array_unique($ids));
    }
}
