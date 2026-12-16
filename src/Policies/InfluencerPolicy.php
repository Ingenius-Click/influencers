<?php

namespace Ingenius\Influencers\Policies;

use Ingenius\Influencers\Models\Influencer;
use Ingenius\Orders\Constants\InvoicePermissions;

/**
 * Permission names follow CONTRATOS §4.
 */
class InfluencerPolicy
{
    public const VIEW = 'influencers.view';
    public const CREATE = 'influencers.create';
    public const EDIT = 'influencers.edit';
    public const DELETE = 'influencers.delete';
    public const REPORT_VIEW = 'influencers.report.view';
    public const CODES_SEND = 'influencers.codes.send';

    public function viewAny($user): bool
    {
        return $this->allows($user, self::VIEW);
    }

    public function view($user, Influencer $influencer): bool
    {
        return $this->allows($user, self::VIEW);
    }

    public function create($user): bool
    {
        return $this->allows($user, self::CREATE);
    }

    public function update($user, Influencer $influencer): bool
    {
        return $this->allows($user, self::EDIT);
    }

    public function delete($user, Influencer $influencer): bool
    {
        return $this->allows($user, self::DELETE);
    }

    public function viewReport($user): bool
    {
        return $this->allows($user, self::REPORT_VIEW);
    }

    /** Manual invoice code selector (README §10): influencers.view OR invoices.create-manual. */
    public function selectCode($user): bool
    {
        return $this->allows($user, self::VIEW) || $this->allows($user, InvoicePermissions::INVOICE_CREATE_MANUAL);
    }

    public function sendCode($user): bool
    {
        return $this->allows($user, self::CODES_SEND);
    }

    protected function allows($user, string $permission): bool
    {
        $userClass = tenant_user_class();

        if ($user && is_object($user) && is_a($user, $userClass)) {
            return $user->can($permission);
        }

        return false;
    }
}
