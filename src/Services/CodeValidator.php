<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ingenius\Influencers\Context\InfluencerContext;
use Ingenius\Influencers\Models\InfluencerCode;

/**
 * RULE-001 (format), RULE-002 (unique) and DEC-015 (no collision with product/variant/category names or SKUs).
 */
class CodeValidator
{
    public const FORMAT = '/^[A-Z0-9]{4,6}$/';

    /** Tables and columns compared with exact, case-insensitive match (DEC-015). */
    protected const COLLISIONS = [
        ['products', 'name'],
        ['products', 'sku'],
        ['product_variants', 'sku'],
        ['categories', 'name'],
    ];

    /**
     * @return array<int, string> error messages; empty when valid
     */
    public function validate(string $code, ?int $ignoreId = null): array
    {
        $code = (string) InfluencerContext::normalize($code);

        if (! preg_match(self::FORMAT, $code)) {
            return [__('influencers::messages.code.format')];
        }

        $errors = [];

        $taken = InfluencerCode::query()
            ->where('code', $code)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            $errors[] = __('influencers::messages.code.taken');
        }

        foreach (self::COLLISIONS as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            if (DB::table($table)->whereRaw("UPPER({$column}) = ?", [$code])->exists()) {
                $errors[] = __('influencers::messages.code.collision');
                break;
            }
        }

        return $errors;
    }
}
