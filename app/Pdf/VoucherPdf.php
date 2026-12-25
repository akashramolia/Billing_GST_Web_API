<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Enums\VoucherType;
use App\Exports\ReportExporter;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\EInvoice;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Invoice / voucher PDFs (module 19). */
final class VoucherPdf
{
    public function __construct(private readonly UpiQr $upiQr) {}

    /** @return array<string, mixed> */
    public function viewData(Company $company, Voucher $voucher, string $copy = 'original'): array
    {
        $voucher->loadMissing(['items.unit', 'items.ledger', 'items.product', 'party.state', 'placeOfSupply', 'originalVoucher', 'sources', 'cashBankLedger', 'eInvoice', 'ewayBill']);
        $company->loadMissing('state');
        // Charges after tax on a bill from Tally are printed under the tax, not as items (module 24).
        [$charges, $items] = $voucher->items->partition(fn (VoucherItem $i) => $i->isOtherCharge($voucher));
        if ($charges->isNotEmpty()) {
            $voucher = (clone $voucher)->setRelation('items', $items->values());
        }

        $hsn = [];
        foreach ($voucher->items as $i) {
            $k = ($i->hsn_sac ?? '-').'|'.$i->gst_rate;
            $hsn[$k] ??= ['hsn' => $i->hsn_sac ?? '-', 'rate' => $i->gst_rate, 'taxable' => Money::zero(), 'cgst' => Money::zero(), 'sgst' => Money::zero(), 'igst' => Money::zero()];
            foreach (['taxable' => 'taxable_amount', 'cgst' => 'cgst_amount', 'sgst' => 'sgst_amount', 'igst' => 'igst_amount'] as $a => $b) {
                $hsn[$k][$a] = $hsn[$k][$a]->plus(Money::of($i->{$b}));
            }
        }

        // Expense and asset lines are named by their ledger.
        if ($voucher->hasLedgerLines()) {
            $voucher = (clone $voucher)->setRelation('items', $voucher->items->map(function (VoucherItem $i): VoucherItem {
                $line = clone $i;
                $line->description ??= $i->ledger?->name;

                return $line;
            }));
        }

        $title = match ($voucher->voucher_type->value) {
            'sales' => $company->isGstRegistered() ? 'TAX INVOICE' : 'BILL OF SUPPLY',
            'purchase' => 'PURCHASE VOUCHER',
            'credit_note' => 'CREDIT NOTE',
            'debit_note' => 'DEBIT NOTE',
            'receipt' => 'RECEIPT',
            'payment' => 'PAYMENT VOUCHER',
            'delivery_challan' => 'DELIVERY CHALLAN',
            'proforma' => 'PROFORMA INVOICE',
            'purchase_challan' => 'PURCHASE CHALLAN',
            'stock_journal' => 'STOCK VOUCHER',
            'gst_expense' => 'GST EXPENSE VOUCHER',
            'asset_purchase' => 'FIXED ASSET VOUCHER',
            default => 'JOURNAL VOUCHER',
        };

        return [
            'company' => $company,
            'v' => $voucher,
            'charges' => $charges,
            'title' => $title,
            'copy' => match (true) {
                $voucher->voucher_type === VoucherType::Proforma => 'This is not a tax invoice',
                // CGST Rule 55: copies of a delivery challan.
                $voucher->voucher_type === VoucherType::DeliveryChallan => ['original' => 'Original for Consignee', 'duplicate' => 'Duplicate for Transporter', 'triplicate' => 'Triplicate for Consigner'][$copy] ?? '',
                $voucher->voucher_type->hasLedgerLines() || $voucher->voucher_type === VoucherType::PurchaseChallan => '',
                default => ['original' => 'Original for Recipient', 'duplicate' => 'Duplicate for Transporter', 'triplicate' => 'Triplicate for Supplier'][$copy] ?? '',
            },
            'logo' => $this->dataUri($company->logo_path),
            'signature' => $this->dataUri($company->signature_path),
            'qr' => $this->qr($company, $voucher),
            // The portal's signed QR code; large, because it holds about a thousand letters (module 28).
            'irnQr' => $voucher->eInvoice?->status === EInvoice::ACTIVE && $voucher->eInvoice->signed_qr ? QrImage::dataUri($voucher->eInvoice->signed_qr, 4) : null,
            'hsn' => array_values($hsn),
            'words' => Money::inWords($voucher->grand_total),
            'm' => fn ($v) => Money::format($v),
            'address' => ReportExporter::address($company),
            'billNos' => $this->billNos($voucher),
            'showDiscount' => (bool) $company->setting('show_discount_column') && $voucher->items->contains(fn ($i) => Money::of($i->discount_pct)->isPositive()),
        ];
    }

    public function render(Company $company, Voucher $voucher, ?string $format = null, string $copy = 'original'): \Barryvdh\DomPDF\PDF
    {
        $data = $this->viewData($company, $voucher, $copy);
        if (! $voucher->voucher_type->hasItems()) {
            return self::withPageNumbers(Pdf::loadView('pdf.vouchers.ledger_voucher', $data)->setPaper('a5', 'landscape'));
        }
        // Explicit format → the invoice's own choice → company default (T-076). Designs come from the code
        // list, not the invoice_templates table, which may not have every design seeded on a server.
        $code = $format ?? $voucher->template ?? (string) $company->setting('invoice_template');
        [, , $view, $paper] = InvoiceDesigns::ALL[$code] ?? InvoiceDesigns::ALL['classic'];

        // Header and footer stay fixed on every page (T-214).
        return FixedPagePdf::render($view, $data, $paper);
    }

    /** "Page X of Y" on every page and "Continued on next page" on all but the last (T-214). */
    private static function withPageNumbers(\Barryvdh\DomPDF\PDF $pdf): \Barryvdh\DomPDF\PDF
    {
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $w = $canvas->get_width();
        $y = $canvas->get_height() - 18;
        $canvas->page_script(function (int $page, int $count, Canvas $c, FontMetrics $fm) use ($font, $w, $y): void {
            if ($count < 2) {
                return;
            }
            $grey = [0.39, 0.45, 0.55];
            $text = 'Page '.$page.' of '.$count;
            $c->text($w - 20 - $fm->getTextWidth($text, $font, 7), $y, $text, $font, 7, $grey);
            if ($page < $count) {
                $more = 'Continued on next page…';
                $c->text(($w - $fm->getTextWidth($more, $font, 7)) / 2, $y, $more, $font, 7, $grey);
            }
        });

        return $pdf;
    }

    public function download(Company $company, Voucher $voucher, ?string $format = null, string $copy = 'original'): Response
    {
        return $this->render($company, $voucher, $format, $copy)->download($this->filename($voucher));
    }

    public function stream(Company $company, Voucher $voucher, ?string $format = null, string $copy = 'original'): Response
    {
        return $this->render($company, $voucher, $format, $copy)->stream($this->filename($voucher));
    }

    public function filename(Voucher $voucher): string
    {
        return Str::slug($voucher->voucher_type->label().' '.$voucher->voucher_number).'.pdf';
    }

    /** bill_reference_id => bill number, for "Against INV/…" lines on receipts and payments. @return array<int, string> */
    private function billNos(Voucher $voucher): array
    {
        $ids = $voucher->items->flatMap(fn ($i) => array_column($i->allocations ?? [], 'bill_reference_id'))->filter()->unique()->values()->all();

        return $ids === [] ? [] : BillReference::query()->whereIn('id', $ids)->pluck('bill_no', 'id')->map(fn ($n) => (string) $n)->all();
    }

    /** Payment QR with the bill total filled in; the uploaded image as it is when its payee cannot be read (T-223). */
    private function qr(Company $company, Voucher $voucher): ?string
    {
        if ($voucher->voucher_type !== VoucherType::Sales || $voucher->isCancelled()) {
            return null;
        }

        return $this->upiQr->forVoucher($company, $voucher) ?? $this->dataUri($company->invoice_qr_path);
    }

    private function dataUri(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) Storage::disk('local')->get($path));
    }
}
