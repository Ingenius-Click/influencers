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
use Ingenius\Orders\Models\Order;

/**
 * Order attribution (REQ-006) and stale-code warning (REQ-008, RULE-008).
 *
 * Never recalculates prices: units and discount_total_cents come from the product
 * discounts that discounts already applied to the order (context['discounts'], the
 * same data DiscountExtensionForOrderCreation records as DiscountUsage). Runs after it.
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
        // Manual invoice only (S05).
        return ['influencer_code_id' => ['nullable', 'integer', 'exists:influencer_codes,id']];
    }

    public function processOrder(Order $order, array $validatedData, array &$context): array
    {
        if (! InfluencerContext::featureEnabled() || ! empty($context['is_manual_invoice'])) {
            return [];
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
        $max = $codeModel->campaign->max_units_per_order;
        $units = 0;
        $discountTotal = 0;

        foreach ($context['discounts']['product_discounts'] ?? [] as $discount) {
            if ((int) ($discount['campaign_id'] ?? 0) !== $campaignId) {
                continue;
            }

            $quantity = (int) ($discount['quantity'] ?? 1);
            // Same rule as discounts' PromotionalPriceApplicator (P1): only N units get the price.
            $units += $max === null ? $quantity : min($quantity, (int) $max);
            $discountTotal += (int) ($discount['amount_saved'] ?? 0);
        }

        if ($units === 0) {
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
                'influencer_alias' => $attribution->influencer?->alias,
                'campaign_name' => $attribution->campaign?->name,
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
