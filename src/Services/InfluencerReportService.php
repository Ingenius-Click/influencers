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
 * Amounts are orders.total_amount: integer cents in the order's base currency
 * (orders.current_base_currency, OrderAmountTrait::getBaseTotalAmountInCentsAttribute).
 * Rows are also grouped by that currency, so amounts in different currencies are never summed.
 * The date range is applied on orders.created_at (whole days, both ends inclusive).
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
            'a.influencer_id', 'i.alias as influencer_alias', 'i.name as influencer_name',
            'a.campaign_id', 'c.name as campaign_name', 'o.current_base_currency as currency',
        ];
        $bindings = [];

        foreach ([...self::BUCKETS, 'other' => null, 'total' => null] as $bucket => $statuses) {
            if ($bucket === 'total') {
                $condition = '1 = 1';
            } else {
                $list = $statuses ?? $known;
                $condition = 'o.status ' . ($statuses === null ? 'NOT IN' : 'IN') . ' (' . implode(',', array_fill(0, count($list), '?')) . ')';
            }
            foreach (['orders' => '1', 'units' => 'a.units', 'amount_cents' => 'o.total_amount'] as $metric => $expr) {
                $selects[] = "SUM(CASE WHEN {$condition} THEN {$expr} ELSE 0 END) as {$bucket}_{$metric}";
                if ($bucket !== 'total') {
                    array_push($bindings, ...($statuses ?? $known));
                }
            }
        }

        return DB::table('influencer_order_attributions as a')
            ->join('orders as o', 'o.id', '=', 'a.order_id')
            ->leftJoin('influencers as i', 'i.id', '=', 'a.influencer_id')
            ->leftJoin('discount_campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->selectRaw(implode(', ', $selects), $bindings)
            ->whereBetween('o.created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->groupBy('a.influencer_id', 'i.alias', 'i.name', 'a.campaign_id', 'c.name', 'o.current_base_currency')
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

                return $row;
            });
    }
}
