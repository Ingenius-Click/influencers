<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Support\Str;
use Ingenius\Discounts\Models\DiscountCampaign;

class CodeGenerator
{
    public function __construct(protected CodeValidator $validator)
    {
    }

    /**
     * Suggests alias3 + campaign3 (alphanumeric, uppercase, max 6). Always returns a valid code.
     */
    public function suggest(string $alias, DiscountCampaign $campaign): string
    {
        $base = substr($this->clean($alias), 0, 3) . substr($this->clean($campaign->name), 0, 3);
        $base = substr($base, 0, 6);

        foreach ($this->candidates($base) as $candidate) {
            if ($this->isValid($candidate)) {
                return $candidate;
            }
        }

        do {
            $candidate = strtoupper(Str::random(6));
        } while (! $this->isValid($candidate));

        return $candidate;
    }

    protected function candidates(string $base): iterable
    {
        if ($base !== '') {
            yield $base;
        }

        for ($i = 1; $i <= 9; $i++) {
            yield substr($base, 0, 5) . $i;
        }

        for ($i = 10; $i <= 99; $i++) {
            yield substr($base, 0, 4) . $i;
        }
    }

    protected function isValid(string $code): bool
    {
        return $this->validator->validate($code) === [];
    }

    protected function clean(?string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii((string) $value)));
    }
}
