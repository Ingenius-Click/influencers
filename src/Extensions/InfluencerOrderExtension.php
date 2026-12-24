<?php

namespace Ingenius\Influencers\Extensions;

use Illuminate\Http\Request;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Models\InfluencerOrderAttribution;
use Ingenius\Influencers\Services\CampaignEligibilityService;
use Ingenius\Influencers\Services\CartCodeStore;
use Ingenius\Influencers\Services\EligibilityResult;
use Ingenius\Orders\Extensions\BaseOrderExtension;
use Ingenius\Orders\Http\Requests\CreateManualInvoiceRequest;
use Ingenius\Orders\Models\Order;

/**
 * Order attribution (REQ-006) and stale-code warning (REQ-008, RULE-008).
 *
 * Never recalculates prices: units and discount_total_cents come from what discounts
 * already applied to the order (context['discounts'] product and cart discounts, the same
 * data DiscountExtensionForOrderCreation records as DiscountUsage). Runs after it.
 */
class InfluencerOrderExtension extends BaseOrderExtension
{
    public const WARNING_REASONS = [
        EligibilityResult::CAMPAIGN_EXPIRED,
        EligibilityResult::CAMPAIGN_INACTIVE,
        EligibilityResult::CAMPAIGN_EXHAUSTED,
    ];

    public function getValidationRules(Request $request): array
    {
        // Manual invoice only (S05): the storefront order never takes a code id from the body.
        if (! $request instanceof CreateManualInvoiceRequest) {
            return [];
        }

        // Active code whose influencer is not soft-deleted; finished campaigns are allowed (late invoices).
        return ['influencer_code_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('influencer_codes', 'id')
            ->where('status', 'active')
            ->whereIn('influencer_id', fn ($q) => $q->select('id')->from('influencers')->whereNull('deleted_at'))]];
    }

    public function processOrder(Order $order, array $validatedData, array &$context): array
    {
        if (! InfluencerContext::featureEnabled()) {
            return [];
        }

        // CreateOrderAction::handle(…, $isManual) puts it in the context (not from the request).
        if (! empty($context['is_manual_invoice'])) {
            return $this->attributeManualInvoice($order, $validatedData, $context);
        }

        $influencerContext = app(InfluencerContext::class);
        $code = $influencerContext->code();

        if ($code === null) {
            return [];
        }

        // The cart code ends with the order (inside the transaction: a rollback keeps it).
        app(CartCodeStore::class)->forget();

        $codeModel = $influencerContext->codeModel();

        if ($codeModel === null) {
            return $this->warning($code);
        }

        $campaignId = (int) $codeModel->campaign_id;
        [$units, $discountTotal] = $this->appliedByCampaign($context['discounts'] ?? [], $campaignId);

        // Not attributed only when the influencer campaign gave nothing to this order.
        if ($units === 0 && $discountTotal === 0) {
            return [];
        }

        InfluencerOrderAttribution::create([
            'order_id' => $order->id,
            'influencer_id' => $codeModel->influencer_id,
            'influencer_code_id' => $codeModel->id,
            'code' => $codeModel->code,
            'campaign_id' => $campaignId,
            'units' => $units,
            'discount_total_cents' => $discountTotal,
            'is_manual' => false,
        ]);

        return ['influencer' => ['code' => $codeModel->code, 'units' => $units]];
    }

    /**
     * Units and saving of the campaign as discounts applied them to the order: product
     * discounts (quantity = discounted units) and, for campaigns with max_units_per_order,
     * the capped cart discount (affected_items.discounted_units). A campaign is counted
     * from the cart discount when it appears there, never twice.
     *
     * @return array{0: int, 1: int}
     */
    protected function appliedByCampaign(array $discounts, int $campaignId): array
    {
        $units = 0;
        $total = 0;

        foreach ($discounts['cart_discounts'] ?? [] as $discount) {
            if ((int) ($discount['campaign_id'] ?? 0) !== $campaignId) {
                continue;
            }
            $total += (int) ($discount['amount_saved'] ?? 0);
            foreach ($discount['affected_items'] ?? [] as $item) {
                $units += (int) ($item['discounted_units'] ?? $item['quantity'] ?? 0);
            }
        }

        if ($units > 0 || $total > 0) {
            return [$units, $total];
        }

        foreach ($discounts['product_discounts'] ?? [] as $discount) {
            if ((int) ($discount['campaign_id'] ?? 0) === $campaignId) {
                $units += (int) ($discount['quantity'] ?? 1);
                $total += (int) ($discount['amount_saved'] ?? 0);
            }
        }

        return [$units, $total];
    }

    /**
     * REQ-009: manual invoice with influencer_code_id → attribution is_manual=true. The
     * header/cart code is never used here. Prices are untouched (product_price_overrides rule).
     *
     * Units and saving come from the campaign's discounts in the context when there are any;
     * otherwise (manual invoices are built without the cart, so there are usually none) units =
     * quantity of the campaign's target products in the order and discount_total_cents = 0.
     */
    protected function attributeManualInvoice(Order $order, array $validatedData, array $context): array
    {
        $codeId = $validatedData['influencer_code_id'] ?? null;

        if (empty($codeId)) {
            return [];
        }

        $codeModel = InfluencerCode::query()->with('campaign')->find($codeId);

        if (! $codeModel) {
            return [];
        }

        $campaignId = (int) $codeModel->campaign_id;
        [$units, $discountTotal] = $this->appliedByCampaign($context['discounts'] ?? [], $campaignId);

        if ($units === 0 && $discountTotal === 0) {
            $units = $this->targetUnitsInOrder($order, $codeModel);
        }

        InfluencerOrderAttribution::create([
            'order_id' => $order->id,
            'influencer_id' => $codeModel->influencer_id,
            'influencer_code_id' => $codeModel->id,
            'code' => $codeModel->code,
            'campaign_id' => $campaignId,
            'units' => $units,
            'discount_total_cents' => $discountTotal,
            'is_manual' => true,
        ]);

        return ['influencer' => ['code' => $codeModel->code, 'units' => $units]];
    }

    /** Quantity of the order lines whose product is an apply_to target of the code's campaign. */
    protected function targetUnitsInOrder(Order $order, InfluencerCode $codeModel): int
    {
        $products = app(\Ingenius\Influencers\Services\InfluencerProductService::class);
        $targetIds = $products->targetProductIds($codeModel->campaign);

        return (int) $order->products()
            ->when($targetIds !== null, fn ($q) => $q->whereIn('productible_id', $targetIds))
            ->sum('quantity');
    }

    /** influencer_warning (CONTRATOS §1) when the code exists but its campaign no longer gives the price. */
    protected function warning(string $code): array
    {
        $model = InfluencerCode::query()->with(['campaign', 'influencer'])->where('code', $code)->first();

        if (! $model) {
            return [];
        }

        $reason = app(CampaignEligibilityService::class)->checkCode($model)->reason;

        if (! in_array($reason, self::WARNING_REASONS, true)) {
            return [];
        }

        return ['influencer_warning' => ['code' => $code, 'reason' => $reason]];
    }

    public function extendOrderArray(Order $order, array $orderArray): array
    {
        if (! InfluencerContext::featureEnabled()) {
            return $orderArray;
        }

        $attribution = InfluencerOrderAttribution::query()
            ->with(['influencer:id,alias', 'campaign:id,name'])
            ->where('order_id', $order->id)
            ->first();

        if ($attribution) {
            $orderArray['influencer'] = [
                'code' => $attribution->code,
                'influencer_alias' => $attribution->influencer_alias ?? $attribution->influencer?->alias,
                'campaign_name' => $attribution->campaign_name ?? $attribution->campaign?->name,
            ];
        }

        return $orderArray;
    }

    /** After DiscountExtensionForOrderCreation (10), before ShipmentExtension (95). */
    public function getPriority(): int
    {
        return 20;
    }

    public function getName(): string
    {
        return 'InfluencerAttribution';
    }
}
