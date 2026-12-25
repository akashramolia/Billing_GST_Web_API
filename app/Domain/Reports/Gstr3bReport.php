<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Gst\Returns\Gstr3b;
use App\Domain\Gst\Returns\ReturnPeriod;

/** GSTR-3B from the books. filters: return_month, return_type (monthly or quarterly) */
final class Gstr3bReport extends GstReturnReport implements PortalFileReport
{
    public function key(): string
    {
        return 'gstr-3b';
    }

    public function title(): string
    {
        return 'GSTR-3B';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'table', 'label' => 'Table', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Details', 'type' => 'text'],
            ['key' => 'taxable', 'label' => 'Taxable value', 'type' => 'money'],
            ['key' => 'igst', 'label' => 'IGST', 'type' => 'money'],
            ['key' => 'cgst', 'label' => 'CGST', 'type' => 'money'],
            ['key' => 'sgst', 'label' => 'SGST', 'type' => 'money'],
        ];
    }

    /** GSTR-3B has no IFF: it is monthly, or quarterly for QRMP. */
    protected function period(array $f): ReturnPeriod
    {
        return ReturnPeriod::make($f['return_month'] ?? null, str_starts_with((string) ($f['return_type'] ?? ''), 'quarterly') ? 'quarterly' : 'monthly');
    }

    protected function rows(array $f): array
    {
        $return = new Gstr3b($this->company(), $this->period($f));

        return [$return->rows(), $return->totals()];
    }

    public function portalFile(array $filters): array
    {
        $return = new Gstr3b($this->company(), $this->period($filters));

        return ['name' => $return->fileName(), 'json' => $return->json()];
    }
}
