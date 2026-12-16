<?php

namespace Ingenius\Influencers\Exports;

use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * REQ-007: the report as xlsx (openspout, streamed row by row). Same columns and figures
 * as the JSON (InfluencerReportService::build); headers from lang/{locale}/report.php.
 */
class InfluencerReportXlsx
{
    public const COLUMNS = [
        'influencer_alias', 'influencer_name', 'campaign_name', 'currency',
        'sales_orders', 'sales_units', 'sales_amount_cents',
        'pending_orders', 'pending_units', 'pending_amount_cents',
        'cancelled_orders', 'cancelled_units', 'cancelled_amount_cents',
        'other_orders', 'other_units', 'other_amount_cents',
        'total_orders', 'total_units', 'total_amount_cents',
    ];

    /** Writes the xlsx to $path ('php://output' to stream it). */
    public function write(Collection $rows, string $path): void
    {
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(array_map(fn ($c) => __("influencers::report.columns.{$c}"), self::COLUMNS)));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(fn ($c) => $row[$c] ?? null, self::COLUMNS)));
        }

        $writer->close();
    }
}
