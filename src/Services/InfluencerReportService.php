<?php

namespace Ingenius\Influencers\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * REQ-007: attributed orders grouped by influencer and campaign, by the real order status.
 *
 * - sales: paid (payforms PaidOrderStatus) + completed (orders OrderStatusEnum);
 * - pending: new; cancelled: cancelled; other: any other status, so the totals add up.
 *
 * *_amount_cents = total of the attributed orders (orders.total_amount, the whole order, not only
 * the campaign products; decided by the person, README §10). Labelled "attributed orders amount".
 * Amounts are orders.total_amount: integer cents in the order's base currency
 * (orders.current_base_currency, OrderAmountTrait::getBaseTotalAmountInCentsAttribute).
 * Rows are also grouped by that currency: one row per influencer, campaign AND currency,
 * so amounts in different currencies are never summed.
 * The date range is applied on orders.created_at, whole days (both ends inclusive) in the
 * application timezone (config app.timezone), which is the one orders.created_at is stored in.
 * A single aggregate query (no N+1).
 */
class InfluencerReportService
{
    public const BUCKETS = [
        'sales' => ['paid', 'completed'],
        'pending' => ['new'],
        'cancelled' => ['cancelled'],
    ];

    public function build(Carbon $from, Carbon $to): Collection
    {
        $known = array_merge(...array_values(self::BUCKETS));
        $selects = [
            'a.influencer_id', 'COALESCE(MAX(a.influencer_alias), i.alias) as influencer_alias', 'i.name as influencer_name',
            'a.campaign_id', 'COALESCE(MAX(a.campaign_name), c.name) as campaign_name',
            '(c.deleted_at IS NOT NULL) as campaign_deleted', 'o.current_base_currency as currency',
        ];
        $bindings = [];

        // Each bucket: [SQL condition, its bindings]. Bindings are added next to the
        // placeholder they fill, once per metric, so they always stay in step.
        $conditions = ['total' => ['1 = 1', []]];
        foreach (self::BUCKETS as $bucket => $statuses) {
            $conditions[$bucket] = ['o.status IN (' . $this->placeholders($statuses) . ')', $statuses];
        }
        $conditions['other'] = ['o.status NOT IN (' . $this->placeholders($known) . ')', $known];

        foreach (['sales', 'pending', 'cancelled', 'other', 'total'] as $bucket) {
            [$condition, $statusBindings] = $conditions[$bucket];
            foreach (['orders' => '1', 'units' => 'a.units', 'amount_cents' => 'o.total_amount'] as $metric => $expr) {
                $selects[] = "SUM(CASE WHEN {$condition} THEN {$expr} ELSE 0 END) as {$bucket}_{$metric}";
                array_push($bindings, ...$statusBindings);
            }
        }

        return DB::table('influencer_order_attributions as a')
            ->join('orders as o', 'o.id', '=', 'a.order_id')
            ->leftJoin('influencers as i', 'i.id', '=', 'a.influencer_id')
            ->leftJoin('discount_campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->selectRaw(implode(', ', $selects), $bindings)
            ->whereBetween('o.created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->groupBy('a.influencer_id', 'i.alias', 'i.name', 'a.campaign_id', 'c.name', 'c.deleted_at', 'o.current_base_currency')
            ->orderBy('i.alias')
            ->orderBy('a.campaign_id')
            ->get()
            ->map(function ($row) {
                $row = (array) $row;
                foreach ($row as $key => $value) {
                    if (in_array($key, ['influencer_id', 'campaign_id'], true) || preg_match('/_(orders|units|amount_cents)$/', $key)) {
                        $row[$key] = (int) $value;
                    }
                }

                $row['campaign_deleted'] = (bool) $row['campaign_deleted'];

                return $row;
            });
    }

    protected function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
