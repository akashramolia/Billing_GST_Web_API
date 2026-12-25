<?php

declare(strict_types=1);

use App\Actions\Gst\EInvoiceActions;
use App\Actions\Gst\EwayBillActions;
use App\Domain\Accounting\VoucherService;
use App\Domain\Backup\CompanyBackup;
use App\Domain\Backup\CompanyRestore;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Portal\EInvoiceAnswer;
use App\Enums\VoucherType as T;
use App\Filament\App\Pages\EInvoiceCancel;
use App\Filament\App\Pages\EInvoiceGenerate;
use App\Filament\App\Pages\EInvoiceLogin;
use App\Filament\App\Pages\EwayBillCancel;
use App\Filament\App\Pages\EwayBillGenerate;
use App\Filament\App\Pages\EwayBillLogin;
use App\Filament\App\Pages\EwayBillPrint;
use App\Models\EInvoice;
use App\Models\EwayBill;
use App\Models\PortalLogin;
use App\Models\Voucher;
use App\Pdf\VoucherPdf;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** E-way bills and e-invoices (module 28, T-245). */
function signedQr(Voucher $v, string $irn, array $change = []): string
{
    $data = $change + ['SellerGstin' => '24AAACC1206D1ZM', 'BuyerGstin' => '27AAACR5055K1Z7', 'DocNo' => $v->voucher_number, 'DocTyp' => $v->voucher_type === T::CreditNote ? 'CRN' : 'INV',
        'DocDt' => $v->date->format('d/m/Y'), 'TotInvVal' => (float) $v->grand_total, 'ItemCnt' => 1, 'MainHsnCode' => '8504', 'Irn' => $irn, 'IrnDt' => '2026-12-20 12:05:00'];
    $b = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

    return $b('{"alg":"RS256"}').'.'.$b(json_encode(['data' => json_encode($data), 'iss' => 'NIC'])).'.'.$b(random_bytes(256));
}

beforeEach(function () {
    $this->travelTo('2026-12-20 12:00:00');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->company->update(['gstin' => '24AAACC1206D1ZM', 'address' => '12 Ring Road', 'city' => 'Surat', 'pincode' => '395001']);
    $this->base = '/api/v1/companies/'.$this->company->id;
    $this->buyer = $this->party('Mumbai Mart', 'customer', '27');
    $this->buyer->update(['gstin' => '27AAACR5055K1Z7', 'address' => '5 Station Road', 'city' => 'Mumbai', 'pincode' => '400001']);
    $this->product = $this->product('Motor', '18', '100', '500');
    $this->product->update(['hsn_sac' => '85044010']);
    $this->sale = fn (string $rate = '30000', array $more = []): Voucher => $this->voucher(T::Sales, $more + ['date' => '2026-12-20', 'party_ledger_id' => $this->buyer->id,
        'items' => [['product_id' => $this->product->id, 'qty' => '2', 'rate' => $rate, 'discount_pct' => '10']]]);
    $this->road = ['transport_mode' => 1, 'distance_km' => 290, 'vehicle_no' => 'gj 05 ab 1234', 'vehicle_type' => 'R'];
});

it('makes the e-way bill file, takes the number and works out the validity', function () {
    $v = ($this->sale)();
    $actions = app(EwayBillActions::class);
    expect(fn () => $actions->file($this->company, [$v->id]))->toThrow(DomainException::class, 'transport details are missing');
    $e = $actions->saveDetails($this->company, $v, $this->road, $this->user);
    $actions->saveDetails($this->company, $v, ['distance_km' => 300] + $this->road, $this->user);
    expect(EwayBill::query()->count())->toBe(1)->and($e->vehicle_no)->toBe('GJ05AB1234');

    $file = json_decode($actions->file($this->company, [$v->id]), true);
    $b = $file['billLists'][0];
    expect($file['version'])->toBe('1.0.0621')
        ->and($b)->toMatchArray(['userGstin' => '24AAACC1206D1ZM', 'supplyType' => 'O', 'subSupplyType' => 1, 'docType' => 'INV', 'docNo' => $v->voucher_number, 'docDate' => '20/12/2026',
            'fromPincode' => 395001, 'fromStateCode' => 24, 'toGstin' => '27AAACR5055K1Z7', 'toPincode' => 400001, 'actualToStateCode' => 27, 'totalValue' => 54000, 'igstValue' => 9720, 'cgstValue' => 0,
            'totInvValue' => 63720, 'transDistance' => 300, 'vehicleNo' => 'GJ05AB1234', 'mainHsnCode' => 85044010])
        ->and($b['itemList'][0])->toMatchArray(['hsnCode' => 85044010, 'quantity' => 2, 'taxableAmount' => 54000, 'igstRate' => 18, 'cgstRate' => 0]);

    $actions->recordNumber($e->fresh(), '2412 3456 7890', '2026-12-20 11:00');
    $e = $e->fresh();
    expect($e->number)->toBe('241234567890')->and($e->valid_until->format('Y-m-d H:i'))->toBe('2026-12-22 23:59')
        ->and(EwayBillActions::candidates()->count())->toBe(0);
    expect(fn () => $actions->saveDetails($this->company, $v, $this->road, $this->user))->toThrow(DomainException::class, 'already has one');
});

it('checks the transport details', function (array $change, string $field) {
    try {
        app(EwayBillActions::class)->saveDetails($this->company, ($this->sale)(), $change + $this->road, $this->user);
        $this->fail('accepted');
    } catch (DomainException $e) {
        expect(array_keys($e->errors))->toBe([$field]);
    }
})->with([
    'no vehicle' => [['vehicle_no' => ''], 'vehicle_no'],
    'bad vehicle' => [['vehicle_no' => 'TRUCK'], 'vehicle_no'],
    'short transporter' => [['transporter_id' => '24ABC'], 'transporter_id'],
    'rail without paper' => [['transport_mode' => 2], 'transport_doc_no'],
    'old paper' => [['transport_doc_no' => 'LR1', 'transport_doc_date' => '2026-12-01'], 'transport_doc_date'],
]);

it('says what is missing before the file is made', function () {
    $this->buyer->update(['pincode' => null]);
    $this->product->update(['hsn_sac' => null]);
    $v = ($this->sale)();
    app(EwayBillActions::class)->saveDetails($this->company, $v, $this->road, $this->user);
    foreach ([EwayBillActions::class, EInvoiceActions::class] as $class) {
        expect(fn () => app($class)->file($this->company, [$v->id]))->toThrow(DomainException::class, $v->voucher_number.': PIN code of Mumbai Mart is missing, HSN code of Motor is missing.');
    }
});

it('covers purchases, returns and challans, and leaves out services', function () {
    $actions = app(EwayBillActions::class);
    $file = fn (Voucher $v): array => json_decode($actions->file($this->company, [$v->id]), true)['billLists'][0];
    $row = fn (array $more) => $more + ['date' => '2026-12-20', 'party_ledger_id' => $this->buyer->id, 'items' => [['product_id' => $this->product->id, 'qty' => '1', 'rate' => '60000']]];

    $p = $this->voucher(T::Purchase, $row(['reference_no' => 'SB-9', 'reference_date' => '2026-12-19']));
    $actions->saveDetails($this->company, $p, $this->road, $this->user);
    expect($file($p))->toMatchArray(['supplyType' => 'I', 'subSupplyType' => 1, 'docNo' => 'SB-9', 'docDate' => '19/12/2026', 'fromGstin' => '27AAACR5055K1Z7', 'toGstin' => '24AAACC1206D1ZM']);

    $c = $this->voucher(T::DeliveryChallan, $row([]));
    $actions->saveDetails($this->company, $c, ['sub_type' => 4] + $this->road, $this->user);
    expect($file($c))->toMatchArray(['supplyType' => 'O', 'subSupplyType' => 4, 'subSupplyDesc' => '', 'docType' => 'CHL']);

    $n = $this->voucher(T::CreditNote, $row(['reason' => 'Sales return', 'original_voucher_id' => ($this->sale)('60000')->id]));
    $actions->saveDetails($this->company, $n, $this->road, $this->user);
    expect($file($n))->toMatchArray(['supplyType' => 'I', 'subSupplyType' => 7, 'docType' => 'CHL']);

    $this->product->update(['type' => 'service']);
    expect(EwayBillActions::candidates()->count())->toBe(0);
});

it('makes the e-invoice file and reads the portal answer', function () {
    $v = ($this->sale)();
    $cash = $this->party('Walk in');
    $this->voucher(T::Sales, ['date' => '2026-12-20', 'party_ledger_id' => $cash->id, 'items' => [['product_id' => $this->product->id, 'qty' => '1', 'rate' => '100']]]);
    $actions = app(EInvoiceActions::class);
    expect(EInvoiceActions::candidates()->pluck('id')->all())->toBe([$v->id]);
    $file = json_decode($actions->file($this->company, [$v->id]), true);
    expect($file)->toHaveCount(1)->and($file[0]['Version'])->toBe('1.1')
        ->and($file[0]['DocDtls'])->toBe(['Typ' => 'INV', 'No' => $v->voucher_number, 'Dt' => '20/12/2026'])
        ->and($file[0]['SellerDtls'])->toMatchArray(['Gstin' => '24AAACC1206D1ZM', 'Loc' => 'Surat', 'Pin' => 395001, 'Stcd' => '24'])
        ->and($file[0]['BuyerDtls'])->toMatchArray(['Gstin' => '27AAACR5055K1Z7', 'Pos' => '27', 'Stcd' => '27'])
        ->and($file[0]['ItemList'][0])->toMatchArray(['SlNo' => '1', 'IsServc' => 'N', 'UnitPrice' => 30000, 'TotAmt' => 60000, 'Discount' => 6000, 'AssAmt' => 54000, 'GstRt' => 18, 'IgstAmt' => 9720, 'TotItemVal' => 63720])
        ->and($file[0]['ValDtls'])->toMatchArray(['AssVal' => 54000, 'IgstVal' => 9720, 'TotInvVal' => 63720])
        ->and($file[0])->not->toHaveKey('RefDtls');

    $irn = str_repeat('ab12', 16);
    $answer = fn (string $qr): string => json_encode([['AckNo' => 112610012345678, 'AckDt' => '2026-12-20 12:05:00', 'Irn' => $irn, 'SignedQRCode' => $qr, 'Status' => 'ACT']]);
    $this->travelTo('2026-12-20 12:10:00');
    $wrong = $actions->import($this->company, $answer(signedQr($v, $irn, ['TotInvVal' => 1])), $this->user);
    expect($wrong['added'])->toBe(0)->and($wrong['skipped'][0])->toContain('its total is 1.00');
    expect($actions->import($this->company, $answer(signedQr($v, $irn, ['SellerGstin' => '27AAACR5055K1Z7'])), $this->user)['added'])->toBe(0)
        ->and($actions->import($this->company, $answer(signedQr($v, $irn)), $this->user))->toBe(['added' => 1, 'skipped' => []])
        ->and($actions->import($this->company, $answer(signedQr($v, $irn)), $this->user)['skipped'][0])->toContain('already has');
    expect(fn () => $actions->import($this->company, '{"a":1}', $this->user))->toThrow(DomainException::class, 'No e-invoice was found');

    $data = app(VoucherPdf::class)->viewData($this->company, $v->fresh());
    expect($data['irnQr'])->toStartWith('data:image/png');
    foreach (['classic', 'modern', 'compact', 'miracle', 'tally'] as $design) {
        expect(view('pdf.invoices.'.$design, $data)->render())->toContain(substr($irn, 0, 32));
    }
});

it('keeps a bill with an e-invoice or fresh e-way bill as it is, and cancels only within 24 hours', function () {
    $v = ($this->sale)();
    $eway = app(EwayBillActions::class);
    $inv = app(EInvoiceActions::class);
    $service = app(VoucherService::class);
    $i = $inv->record($this->company, $v, EInvoiceAnswer::make(str_repeat('cd34', 16), '1', '2026-12-20 11:00', null), $this->user);
    $e = $eway->recordNumber($eway->saveDetails($this->company, $v, $this->road, $this->user), '241234567890', '2026-12-20 11:30');

    expect(fn () => $service->cancel($v, 'x', $this->user))->toThrow(DomainException::class, 'has an e-invoice')
        ->and(fn () => $inv->cancel($i, 2))->toThrow(DomainException::class, 'Cancel e-way bill 241234567890')
        ->and(fn () => $eway->cancel($e, 2, null, '2026-12-19 10:00'))->toThrow(DomainException::class, 'can not be before');
    $eway->cancel($e, 2, 'Order cancelled');
    $this->travel(2)->days();
    expect(fn () => $inv->cancel($i, 2))->toThrow(DomainException::class, 'only within 24 hours');
    $inv->cancel($i, 2, null, '2026-12-20 20:00');
    expect(fn () => $service->delete($v, $this->user))->toThrow(DomainException::class, 'can not be deleted');
    $service->cancel($v, 'Order cancelled', $this->user);
    expect($v->fresh()->isCancelled())->toBeTrue()->and(EInvoiceActions::candidates()->count())->toBe(0);

    // After 24 hours an e-way bill can't be cancelled on the portal any more, so it no longer holds the bill.
    $w = ($this->sale)();
    $eway->recordNumber($eway->saveDetails($this->company, $w, $this->road, $this->user), '241234567891');
    expect(fn () => $service->cancel($w, 'x', $this->user))->toThrow(DomainException::class, 'Cancel the e-way bill first');
    $this->travel(25)->hours();
    expect($service->cancel($w, 'x', $this->user)->isCancelled())->toBeTrue();
});

it('does all of it over the API, with registers, and only for the own company', function () {
    Sanctum::actingAs($this->user);
    $v = ($this->sale)();
    ($this->sale)('100');
    $this->getJson($this->base.'/eway-bills/pending')->assertOk()->assertJsonPath('meta.totals', ['count' => 1, 'amount' => '63720.00'])->assertJsonPath('data.0.problems', []);
    $this->getJson($this->base.'/eway-bills/pending?all=1')->assertJsonPath('meta.totals.count', 2);
    $id = $this->postJson($this->base.'/eway-bills', ['voucher_id' => $v->id] + $this->road)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->postJson($this->base.'/eway-bills/file', ['voucher_ids' => [$v->id]])->assertOk()->assertHeader('content-type', 'application/json')->assertJsonPath('billLists.0.docNo', $v->voucher_number);
    $this->getJson($this->base."/eway-bills/{$id}/pdf")->assertNotFound();
    $this->postJson($this->base."/eway-bills/{$id}/number", ['number' => '123'])->assertUnprocessable();
    $this->postJson($this->base."/eway-bills/{$id}/number", ['number' => '241234567890'])->assertOk()->assertJsonPath('data.status', 'active');
    $this->get($this->base."/eway-bills/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->getJson($this->base.'/eway-bills?status=active')->assertJsonPath('meta.totals', ['count' => 1, 'amount' => '63720.00']);

    $this->getJson($this->base.'/e-invoices/pending')->assertJsonPath('meta.totals.count', 2);
    $this->postJson($this->base.'/e-invoices/file', ['voucher_ids' => [$v->id]])->assertOk()->assertJsonPath('0.DocDtls.Typ', 'INV');
    $irn = str_repeat('ef56', 16);
    $this->travelTo('2026-12-20 12:10:00');
    $qr = signedQr($v, $irn);
    $this->post($this->base.'/e-invoices/import', ['file' => UploadedFile::fake()->createWithContent('a.json', json_encode(['Irn' => $irn, 'AckNo' => '9', 'AckDt' => '2026-12-20 12:05:00', 'SignedQRCode' => $qr]))], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.added', 1);
    $inv = EInvoice::query()->sole()->id;
    $this->getJson($this->base.'/e-invoices')->assertJsonPath('data.0.irn', $irn)->assertJsonPath('data.0.has_qr', true);
    $this->getJson($this->base.'/sales-invoices/'.$v->id)->assertJsonPath('data.e_invoice.irn', $irn)->assertJsonPath('data.eway_bill.number', '241234567890');
    foreach (['eway-bill-register' => 'number', 'e-invoice-register' => 'irn'] as $report => $key) {
        $this->getJson($this->base."/reports/{$report}?from=2026-12-01&to=2026-12-31")->assertOk()->assertJsonPath('meta.totals.amount', '63720.00')->assertJsonPath("data.0.{$key}", $key === 'irn' ? $irn : '241234567890');
    }
    $this->postJson($this->base."/eway-bills/{$id}/cancel", ['reason' => 9])->assertUnprocessable();
    $this->postJson($this->base."/eway-bills/{$id}/cancel", ['reason' => 3])->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson($this->base."/e-invoices/{$inv}/cancel", ['reason' => 3])->assertOk();
    $this->getJson($this->base.'/reports/e-invoice-register?from=2026-12-01&to=2026-12-31')->assertJsonPath('meta.totals.amount', '0.00')->assertJsonPath('data.0.status', 'Cancelled');

    $this->putJson($this->base.'/portal-logins/eway', ['username' => 'demo_api', 'password' => 'Secret#1'])->assertOk()->assertJsonPath('data.saved', true)->assertJsonMissing(['password' => 'Secret#1']);
    expect(DB::table('portal_logins')->value('password'))->not->toContain('Secret')->and(PortalLogin::query()->sole()->password)->toBe('Secret#1');
    $this->putJson($this->base.'/portal-logins/other', ['username' => 'a', 'password' => 'b'])->assertNotFound();

    $other = $this->makeUser();
    $theirs = $this->makeCompany($other);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($other);
    $o = '/api/v1/companies/'.$theirs->id;
    $this->getJson($this->base.'/eway-bills')->assertNotFound();
    $this->postJson($o.'/eway-bills', ['voucher_id' => $v->id] + $this->road)->assertNotFound();
    $this->postJson($o."/eway-bills/{$id}/number", ['number' => '241234567899'])->assertNotFound();
    $this->postJson($o."/eway-bills/{$id}/cancel", ['reason' => 1])->assertNotFound();
    $this->getJson($o."/eway-bills/{$id}/pdf")->assertNotFound();
    $this->postJson($o.'/eway-bills/file', ['voucher_ids' => [$v->id]])->assertUnprocessable();
    $this->postJson($o.'/e-invoices', ['voucher_id' => $v->id, 'irn' => $irn])->assertNotFound();
    $this->postJson($o."/e-invoices/{$inv}/cancel", ['reason' => 1])->assertNotFound();
    $this->getJson($o.'/portal-logins')->assertJsonPath('data.0.saved', false);
});

it('works on the web pages', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $v = ($this->sale)();
    $small = ($this->sale)('100');
    Livewire::test(EwayBillGenerate::class)->assertCanSeeTableRecords([$v])->assertCanNotSeeTableRecords([$small])->assertSee('Add transport details')
        ->callTableAction('details', $v, ['transport_mode' => 1, 'distance_km' => 290, 'vehicle_no' => 'x'])->assertNotified()
        ->unmountAction()
        ->callTableAction('details', $v, ['transport_mode' => 1, 'distance_km' => 290, 'vehicle_no' => 'GJ05AB1234', 'vehicle_type' => 'R'])->assertSee('Ready for the portal')
        ->callTableBulkAction('download', [$v])->assertFileDownloaded()
        ->callTableAction('number', $v, ['number' => '241234567890', 'generated_at' => '2026-12-20 11:00:00', 'valid_until' => '2026-12-22 23:59:00']);
    $e = EwayBill::query()->sole();
    expect($e->status)->toBe('active');
    Livewire::test(EwayBillPrint::class)->callTableAction('print', $e)->assertFileDownloaded('eway-bill-241234567890.pdf');
    Livewire::test(EwayBillCancel::class)->callTableAction('cancelOnPortal', $e, ['reason' => 2, 'cancelled_at' => '2026-12-20 12:00:00']);
    expect($e->fresh()->status)->toBe('cancelled');

    $irn = str_repeat('0a9b', 16);
    Livewire::test(EInvoiceGenerate::class)->assertCanSeeTableRecords([$v, $small])->callTableBulkAction('download', [$v])->assertFileDownloaded()
        ->callTableAction('irn', $v, ['irn' => $irn, 'ack_at' => '2026-12-20 11:00:00'])->assertCanNotSeeTableRecords([$v]);
    Livewire::test(EInvoiceCancel::class)->callTableAction('cancelOnPortal', EInvoice::query()->sole(), ['reason' => 2, 'cancelled_at' => '2026-12-20 12:00:00']);
    expect(EInvoice::query()->sole()->status)->toBe('cancelled');

    foreach ([EwayBillLogin::class => 'eway', EInvoiceLogin::class => 'einvoice'] as $page => $service) {
        Livewire::test($page)->callAction('saveLogin', ['username' => 'api_'.$service, 'password' => 'Pw#12345'])->assertSee('api_'.$service)->assertDontSee('Pw#12345');
        expect(PortalLogin::query()->where('service', $service)->sole()->password)->toBe('Pw#12345');
        Livewire::test($page)->callAction('removeLogin')->assertSee('No login details are saved yet');
    }
});

it('goes along in a backup, without the logins', function () {
    Storage::fake('local');
    $v = ($this->sale)();
    $actions = app(EwayBillActions::class);
    $actions->recordNumber($actions->saveDetails($this->company, $v, $this->road, $this->user), '241234567890');
    app(EInvoiceActions::class)->record($this->company, $v, EInvoiceAnswer::make(str_repeat('cd34', 16), '1', '2026-12-20 11:00', null), $this->user);
    PortalLogin::query()->create(['service' => 'eway', 'username' => 'u', 'password' => 'p']);
    $new = app(CompanyRestore::class)->restore(Storage::disk('local')->path(app(CompanyBackup::class)->build($this->company)), $this->user, 'Copy');
    app(CurrentCompany::class)->runAs($new, function () use ($v): void {
        expect(EwayBill::query()->sole()->voucher->voucher_number)->toBe($v->voucher_number)
            ->and(EInvoice::query()->sole()->voucher->company_id)->toBe(EwayBill::query()->sole()->company_id)
            ->and(PortalLogin::query()->count())->toBe(0);
    });
});
