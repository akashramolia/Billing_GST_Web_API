<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Domain\Reports\ReportRegistry;
use App\Exports\ReportExporter;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Ledger;
use App\Models\Voucher;
use App\Pdf\VoucherPdf;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;

/** The PDFs WhatsApp sends: a bill, and a ledger statement in the company's ledger print style (module 33). */
final class Documents
{
    public function __construct(private readonly CurrentCompany $current, private readonly VoucherPdf $voucherPdf, private readonly ReportExporter $exporter) {}

    /** @return array{bytes: string, name: string} */
    public function bill(Company $company, Voucher $voucher): array
    {
        return $this->current->runAs($company, fn (): array => [
            'bytes' => (string) $this->voucherPdf->render($company, $voucher)->output(),
            'name' => $this->voucherPdf->filename($voucher),
        ]);
    }

    /**
     * Statement of a customer's account from the start of the current financial year to today.
     *
     * @return array{bytes: string, name: string, from: string, to: string}
     */
    public function statement(Company $company, Ledger $ledger): array
    {
        return $this->current->runAs($company, function () use ($company, $ledger): array {
            $today = CarbonImmutable::today();
            $year = FinancialYear::query()->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->first()
                ?? FinancialYear::query()->orderByDesc('start_date')->first();
            $from = $year?->start_date->toDateString() ?? $today->startOfYear()->toDateString();
            $to = $today->toDateString();
            [$rows, $meta] = ReportRegistry::make('ledger')->run(['ledger_id' => $ledger->id, 'from' => $from, 'to' => $to]);
            $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $ledger->name), '-');

            return [
                'bytes' => (string) $this->exporter->pdf($company, $rows, $meta)->output(),
                'name' => 'Statement-'.($slug !== '' ? $slug : 'account').'.pdf',
                'from' => $from,
                'to' => $to,
            ];
        });
    }
}
