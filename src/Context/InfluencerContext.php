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

    protected ?string $headerCode = null;

    protected bool $resolved = false;

    protected ?string $code = null;

    protected ?InfluencerCode $codeModel = null;

    /** @var int[] */
    protected array $allowedCampaignIds = [];

    public function __construct(
        protected CartCodeSource $cartCodeSource,
        protected CampaignEligibilityService $eligibility,
    ) {}

    /** Loads the header code (null = no header) and discards anything resolved before. */
    public function setHeaderCode(?string $code): void
    {
        $code = $code === null ? null : strtoupper(trim($code));
        $this->headerCode = $code === '' ? null : $code;
        $this->resolved = false;
    }

    /** Normalized code of the request (header or cart), valid or not. */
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

        $code = $this->headerCode ?? $this->cartCodeSource->currentCode();
        $this->code = $code === null ? null : strtoupper(trim($code));

        if (! $this->code) {
            $this->code = null;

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
