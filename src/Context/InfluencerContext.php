<?php

namespace Ingenius\Influencers\Context;

use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Services\CampaignEligibilityService;

/**
 * Influencer code of the current request (CONTRATOS §4). Registered with scoped():
 * one instance per request/job, never shared between requests (RISK-003).
 *
 * Origin: the X-Influencer-Code header (set by InfluencerCodeMiddleware); if the
 * request did not send it, the code stored for the current cart (CartCodeSource).
 */
class InfluencerContext
{
    public const FEATURE = 'influencer-codes';

    /** Request scopes where the influencer price may be shown (DEC-014, RISK-001). */
    public const SCOPE_NONE = 'none';
    public const SCOPE_LISTING = 'listing';   // /api/shop/products?influencer=<active code>
    public const SCOPE_DETAIL = 'detail';     // /api/shop/products/{id}
    public const SCOPE_CART = 'cart';         // cart, checkout and order routes (cart-code fallback)

    protected ?string $headerCode = null;

    protected string $scope = self::SCOPE_NONE;

    protected bool $resolved = false;

    protected ?string $code = null;

    protected ?InfluencerCode $codeModel = null;

    /** @var int[] */
    protected array $allowedCampaignIds = [];

    public function __construct(
        protected CartCodeSource $cartCodeSource,
        protected CampaignEligibilityService $eligibility,
    ) {}

    /**
     * Loads the request (header code, null = no header, and its scope) and discards
     * anything resolved before. Outside an allowed scope there is no code at all.
     */
    public function setRequest(?string $headerCode, string $scope): void
    {
        $this->headerCode = self::normalize($headerCode);
        $this->scope = $scope;
        $this->resolved = false;
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public static function normalize(?string $code): ?string
    {
        $code = $code === null ? null : strtoupper(trim($code));

        return $code === '' ? null : $code;
    }

    /** Normalized code of the request (header or cart) in an allowed scope, valid or not. */
    public function code(): ?string
    {
        $this->resolve();

        return $this->code;
    }

    /** The code model only when it is eligible (active code, live influencer campaign). */
    public function codeModel(): ?InfluencerCode
    {
        $this->resolve();

        return $this->codeModel;
    }

    /** @return int[] campaign ids allowed for the request code ([] without a valid code) */
    public function allowedCampaignIds(): array
    {
        $this->resolve();

        return $this->allowedCampaignIds;
    }

    protected function resolve(): void
    {
        if ($this->resolved) {
            return;
        }

        $this->resolved = true;
        $this->code = null;
        $this->codeModel = null;
        $this->allowedCampaignIds = [];

        if (! self::featureEnabled()) {
            return;
        }

        if ($this->scope === self::SCOPE_NONE) {
            return;
        }

        $code = $this->headerCode;

        // The cart code is only a fallback on cart/checkout/order routes (DEC-014).
        if ($code === null && $this->scope === self::SCOPE_CART) {
            $code = self::normalize($this->cartCodeSource->currentCode());
        }

        $this->code = $code;

        if ($this->code === null) {
            return;
        }

        $model = InfluencerCode::query()->with(['campaign', 'influencer'])->where('code', $this->code)->first();

        if ($model && $this->eligibility->checkCode($model)->ok) {
            $this->codeModel = $model;
            $this->allowedCampaignIds = [(int) $model->campaign_id];
        }
    }

    public static function featureEnabled(): bool
    {
        $tenant = tenant();

        return $tenant !== null && $tenant->hasFeature(self::FEATURE);
    }
}
