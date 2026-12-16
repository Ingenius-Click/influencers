<?php

namespace Ingenius\Influencers\Services;

use Ingenius\Auth\Helpers\AuthHelper;
use Ingenius\Influencers\Context\CartCodeSource;
use Ingenius\Influencers\Models\InfluencerCartCode;
use Ingenius\Influencers\Models\InfluencerCode;

/**
 * influencer_cart_codes (ENT-003): the code of the current cart, identified like shopcart
 * (ShopCart::loadCartItems): the authenticated user, otherwise the X-Guest-Token header.
 * Registered scoped: current() is read once per request.
 */
class CartCodeStore implements CartCodeSource
{
    public const GUEST_HEADER = 'X-Guest-Token';

    protected bool $loaded = false;

    protected ?string $current = null;

    /** @return array<string, mixed>|null columns identifying the cart, or null when there is no cart */
    protected function owner(): ?array
    {
        $user = AuthHelper::getUser();

        if ($user) {
            return ['owner_type' => tenant_user_class(), 'owner_id' => $user->id];
        }

        $guestToken = request()->header(self::GUEST_HEADER);

        return $guestToken ? ['guest_token' => $guestToken] : null;
    }

    /** Stores (or replaces) the code of the current cart; no write when it already has it. */
    public function remember(InfluencerCode $code): void
    {
        $owner = $this->owner();

        if ($owner === null) {
            return;
        }

        if ($this->currentCode() !== $code->code) {
            InfluencerCartCode::query()->updateOrCreate($owner, [
                'influencer_code_id' => $code->id,
                'campaign_id' => $code->campaign_id,
                'expires_at' => $code->campaign?->end_date,
            ])->touch();
        }

        $this->loaded = true;
        $this->current = $code->code;
    }

    /** Removes the code of the current cart (after the order is created). */
    public function forget(): void
    {
        $owner = $this->owner();

        if ($owner !== null) {
            InfluencerCartCode::query()->where($owner)->delete();
        }

        $this->loaded = true;
        $this->current = null;
    }

    /** Fallback of InfluencerContext (cart scope only): the stored code, valid or not. */
    public function currentCode(): ?string
    {
        if ($this->loaded) {
            return $this->current;
        }

        $this->loaded = true;
        $owner = $this->owner();

        if ($owner === null) {
            return null;
        }

        $this->current = InfluencerCode::query()
            ->join('influencer_cart_codes', 'influencer_cart_codes.influencer_code_id', '=', 'influencer_codes.id')
            ->where(collect($owner)->mapWithKeys(fn ($v, $k) => ["influencer_cart_codes.$k" => $v])->all())
            ->value('influencer_codes.code');

        return $this->current;
    }

    /**
     * auth.login (priority 20, after shopcart's merge): the guest row moves to the user.
     * If the user already had one, the most recent of both is kept.
     */
    public function moveGuestToUser(?string $guestToken, mixed $userId, ?string $userClass): void
    {
        if (! $guestToken || ! $userId || ! $userClass) {
            return;
        }

        $guest = InfluencerCartCode::query()->where('guest_token', $guestToken)->first();

        if (! $guest) {
            return;
        }

        $existing = InfluencerCartCode::query()->where('owner_type', $userClass)->where('owner_id', $userId)->first();

        if ($existing && $existing->updated_at > $guest->updated_at) {
            $guest->delete();

            return;
        }

        $existing?->delete();
        $guest->forceFill(['owner_type' => $userClass, 'owner_id' => $userId, 'guest_token' => null])->save();
    }
}
