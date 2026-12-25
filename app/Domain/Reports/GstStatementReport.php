<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Gst\Returns\GstStatementMatcher;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Models\GstStatement;

/** GSTR-2A / GSTR-2B from the portal beside the books. filters: return_month, match (matched | differs | not_in_books | not_on_portal) */
final class GstStatementReport extends GstReturnReport
{
    public const MATCH = [
        'differs' => GstStatementMatcher::DIFFERS, 'not_in_books' => GstStatementMatcher::ONLY_PORTAL,
        'not_on_portal' => GstStatementMatcher::ONLY_BOOKS, 'matched' => GstStatementMatcher::MATCHED,
    ];

    /** @param '2a'|'2b' $kind */
    public function __construct(private readonly string $kind) {}

    public function key(): string
    {
        return 'gstr-'.$this->kind;
    }

    public function title(): string
    {
        return GstStatement::KINDS[$this->kind];
    }

    protected function period(array $f): ReturnPeriod
    {
        return ReturnPeriod::make($f['return_month'] ?? null);
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'status', 'label' => 'Result', 'type' => 'text'],
            ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
            // print_only: in PDF, Excel and API; the web table shows it under the supplier or leaves it out, to fit 1366 px.
            ['key' => 'gstin', 'label' => 'GSTIN', 'type' => 'text', 'print_only' => true],
            ['key' => 'bill_no', 'label' => 'Bill no', 'type' => 'text'],
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'our_no', 'label' => 'Our voucher', 'type' => 'text', 'print_only' => true],
            ['key' => 'portal_taxable', 'label' => 'Portal value', 'type' => 'money'],
            ['key' => 'books_taxable', 'label' => 'Books value', 'type' => 'money'],
            ['key' => 'portal_tax', 'label' => 'Portal GST', 'type' => 'money'],
            ['key' => 'books_tax', 'label' => 'Books GST', 'type' => 'money'],
            ['key' => 'difference', 'label' => 'Difference', 'type' => 'money'],
            ...($this->kind === '2b' ? [['key' => 'itc', 'label' => 'ITC', 'type' => 'text']] : []),
        ];
    }

    protected function rows(array $f): array
    {
        $month = $this->period($f)->month();
        $statement = GstStatement::query()->where('kind', $this->kind)->where('month', $month)->first();
        $rows = (new GstStatementMatcher)->compare($this->kind, $month);
        if ($statement === null) {
            $this->notes[] = 'No '.$this->title().' file for this month yet. Download the JSON file from the GST portal and upload it here.';
        } else {
            $counts = array_count_values(array_column($rows, 'status'));
            $this->notes[] = 'File '.$statement->file_name.' uploaded '.$statement->updated_at?->format('d-m-Y').'. '
                .implode(', ', array_map(fn (string $s): string => ($counts[$s] ?? 0).' '.lcfirst($s), array_values(self::MATCH))).'.';
            if ($loose = count(array_filter(array_column($rows, 'found_by_amount')))) {
                $this->notes[] = $loose.' found by GSTIN and amount, because the bill number in the books is different or empty.';
            }
        }
        if ($wanted = self::MATCH[$f['match'] ?? ''] ?? null) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => $r['status'] === $wanted));
        }

        return [$rows, self::totalsOf($rows, ['portal_taxable', 'books_taxable', 'portal_tax', 'books_tax', 'difference'])];
    }
}
