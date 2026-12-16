<?php

namespace Ingenius\Influencers\Exports;

use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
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

    /** Free-text columns: always StringCell (openspout turns '=...' strings into formulas). */
    public const TEXT_COLUMNS = ['influencer_alias', 'influencer_name', 'campaign_name', 'currency'];

    /** Writes the xlsx to $path ('php://output' to stream it). */
    public function write(Collection $rows, string $path): void
    {
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(array_map(fn ($c) => __("influencers::report.columns.{$c}"), self::COLUMNS)));

        foreach ($rows as $row) {
            $writer->addRow(new Row(array_map(fn ($c) => $this->cell($c, $row[$c] ?? null), self::COLUMNS)));
        }

        $writer->close();
    }

    protected function cell(string $column, mixed $value): Cell
    {
        if (in_array($column, self::TEXT_COLUMNS, true)) {
            return new StringCell(self::neutralize((string) ($value ?? '')), null);
        }

        return Cell::fromValue($value);
    }

    /** CSV/formula injection: a leading = + - @ tab or CR is prefixed with an apostrophe. */
    public static function neutralize(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }
}
