<?php

namespace Ingenius\Influencers\Exports;

use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * REQ-007: the report as xlsx (openspout, streamed row by row). Same columns and figures
 * as the JSON (InfluencerReportService::build), except *_amount_cents, written in currency
 * units (cents / 100, format #,##0.00) like the screen; headers from lang/{locale}/report.php.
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
            if (! empty($row['campaign_deleted'])) {
                $row['campaign_name'] = __('influencers::report.deleted_campaign', ['name' => $row['campaign_name'] ?? '']);
            }
            $writer->addRow(new Row(array_map(fn ($c) => $this->cell($c, $row[$c] ?? null), self::COLUMNS)));
        }

        $writer->close();
    }

    protected function cell(string $column, mixed $value): Cell
    {
        if (in_array($column, self::TEXT_COLUMNS, true)) {
            return new StringCell(self::neutralize((string) ($value ?? '')), null);
        }

        // Amounts: stored in cents, shown in currency units like the screen (2-decimal number format).
        if (str_ends_with($column, '_amount_cents')) {
            return new NumericCell(round(((int) $value) / 100, 2), (new Style())->setFormat('#,##0.00'));
        }

        return Cell::fromValue($value);
    }

    /** CSV/formula injection: a leading = + - @ tab or CR is prefixed with an apostrophe. */
    public static function neutralize(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }
}
