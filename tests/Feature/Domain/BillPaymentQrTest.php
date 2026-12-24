<?php

declare(strict_types=1);

use App\Enums\VoucherType;
use App\Models\Company;
use App\Pdf\InvoiceDesigns;
use App\Pdf\UpiQr;
use App\Pdf\VoucherPdf;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Storage;

/** T-223: the payment QR on a bill opens the payment app with the bill total filled in (Akash 24 Dec). */
beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, '24');
    $this->client = $this->party('Radhe Pump Industries');
    $this->product = $this->product('Bolt', '18', '1000', '100');
    $this->bill = $this->voucher(VoucherType::Sales, ['date' => '2026-12-12', 'party_ledger_id' => $this->client->id, 'items' => [['product_id' => $this->product->id, 'qty' => '10', 'rate' => '100']]], $this->user);
});

function savePaymentQr(Company $company, string $text): void
{
    $png = (new QRCode(new QROptions(['outputType' => QROutputInterface::GDIMAGE_PNG, 'outputBase64' => false, 'scale' => 6])))->render($text);
    $company->invoice_qr_path = 'companies/'.$company->id.'/qr-'.bin2hex(random_bytes(4)).'.png';
    Storage::disk('local')->put($company->invoice_qr_path, $png);
    $company->save();
}

/** @return array<string, string> what a payment app reads from the printed QR */
function scanBillQr(?string $dataUri): array
{
    expect($dataUri)->toStartWith('data:image/png;base64,');
    $text = UpiQr::read((string) base64_decode(substr((string) $dataUri, 22)));
    expect($text)->toStartWith('upi://pay?');
    parse_str(substr($text, 10), $params);

    return $params;
}

it('puts the bill total into the uploaded UPI QR', function () {
    // An amount, reference and signature in the uploaded QR belong to another payment and must not be carried over.
    savePaymentQr($this->company, 'upi://pay?pa=shop.1@okhdfcbank&pn=Shop%20%26%20Sons&mc=5251&tr=ORDER5&am=5.00&sign=abc');
    $qr = app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'];

    expect(scanBillQr($qr))->toMatchArray(['pa' => 'shop.1@okhdfcbank', 'pn' => 'Shop & Sons', 'mc' => '5251', 'am' => '1180.00', 'cu' => 'INR'])
        ->not->toHaveKeys(['sign', 'tr']);
});

it('keeps the fixed reference of a business QR', function () {
    savePaymentQr($this->company, 'upi://pay?pa=shop@okbizaxis&pn=Shop&mc=5251&aid=x1&tr=BCR2TEST&mode=02&sign=abc');

    expect(scanBillQr(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr']))
        ->toBe(['pa' => 'shop@okbizaxis', 'pn' => 'Shop', 'mc' => '5251', 'tr' => 'BCR2TEST', 'am' => '1180.00', 'cu' => 'INR', 'tn' => 'Bill '.str_replace('/', '-', $this->bill->voucher_number)]);
});

it('reads the UPI ID from a Bharat QR', function () {
    savePaymentQr($this->company, '00020101021126340010A0000005240116shop@examplebank27240010A0000005240106STQ0015204525153033565802IN5904Shop');

    expect(scanBillQr(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr']))
        ->toMatchArray(['pa' => 'shop@examplebank', 'pn' => 'Shop', 'mc' => '5251', 'tr' => 'STQ001', 'am' => '1180.00']);
});

it('makes the QR from the UPI ID when no image is uploaded', function () {
    $this->company->settings = array_merge($this->company->settings ?? [], ['upi_id' => 'shop@upi']);
    $this->company->save();

    expect(scanBillQr(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr']))
        ->toMatchArray(['pa' => 'shop@upi', 'pn' => $this->company->name, 'am' => '1180.00']);
    foreach (array_keys(InvoiceDesigns::ALL) as $code) {
        expect((string) app(VoucherPdf::class)->render($this->company, $this->bill, $code)->output())->toStartWith('%PDF');
    }
});

it('prints the uploaded image unchanged when it is not a UPI QR', function () {
    savePaymentQr($this->company, 'https://example.com/pay');
    $image = (string) Storage::disk('local')->get($this->company->invoice_qr_path);

    expect(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'])->toBe('data:image/png;base64,'.base64_encode($image));
});

it('prints no payment QR on a cancelled bill or without a payee', function () {
    expect(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'])->toBeNull();

    savePaymentQr($this->company, 'upi://pay?pa=shop@upi&pn=Shop');
    $this->bill->status = 'cancelled';
    expect(app(VoucherPdf::class)->viewData($this->company, $this->bill)['qr'])->toBeNull();
});
