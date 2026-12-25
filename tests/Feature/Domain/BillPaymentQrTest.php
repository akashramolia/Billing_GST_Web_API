<?php

declare(strict_types=1);

use App\Enums\VoucherType;
use App\Models\Company;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;
use chillerlan\QRCode\QRCode;

/** T-223, T-265: every sales bill prints a QR for the company's UPI ID with the bill total filled in. */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24');
    $this->client = $this->party('Radhe Pump Industries');
    $this->product = $this->product('Bolt', '18', '1000', '100');
    $this->bill = $this->voucher(VoucherType::Sales, ['date' => '2026-12-12', 'party_ledger_id' => $this->client->id, 'items' => [['product_id' => $this->product->id, 'qty' => '10', 'rate' => '100']]], $this->user);
});

function saveUpiId(Company $company, ?string $upiId): void
{
    $company->settings = array_merge($company->settings ?? [], ['upi_id' => $upiId]);
    $company->save();
}

it('makes the QR from the UPI ID with the bill total on every design', function () {
    saveUpiId($this->company, 'shop.1@okhdfcbank');
    $qr = app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'];
    expect($qr)->toStartWith('data:image/png;base64,');

    // What a payment app reads from the printed QR.
    $text = (string) (new QRCode)->readFromBlob((string) base64_decode(substr($qr, 22)));
    expect($text)->toStartWith('upi://pay?pa=shop.1@okhdfcbank&');
    parse_str(substr($text, 10), $params);
    expect($params)->toBe(['pa' => 'shop.1@okhdfcbank', 'pn' => $this->company->name, 'am' => '1180.00', 'cu' => 'INR', 'tn' => 'Bill '.str_replace('/', '-', $this->bill->voucher_number)]);

    foreach (array_keys(InvoiceDesigns::ALL) as $code) {
        expect((string) app(VoucherPdf::class)->render($this->company, $this->bill, $code)->output())->toStartWith('%PDF');
    }
});

it('prints no QR without a valid UPI ID or on a cancelled bill', function () {
    foreach ([null, 'not a upi id'] as $upiId) {
        saveUpiId($this->company, $upiId);
        expect(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'])->toBeNull();
    }

    saveUpiId($this->company, 'shop@upi');
    $this->bill->status = 'cancelled';
    expect(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'])->toBeNull();
});
