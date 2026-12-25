<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Returns\GstStatementFile;
use App\Domain\Gst\Returns\GstStatementMatcher;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Domain\Reports\PortalFileReport;
use App\Domain\Reports\ReportRegistry;
use App\Enums\VoucherType as T;
use App\Filament\App\Pages\GstReports;
use App\Models\AccountGroup;
use App\Models\GstStatement;
use App\Models\Ledger;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** GSTR-1, IFF, GSTR-3B and the GSTR-2A / 2B comparison (T-243, module 27). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user, attrs: ['gstin' => '24AAACC1206D1ZM']);
    $this->widget = $this->product('Widget', '18', '1000', '50');
    $this->widget->update(['hsn_sac' => '8471']);
    $this->free = $this->product('Books', '0', '100', '10');
    $this->b2b = $this->party('Reg GJ');
    $this->b2b->update(['gstin' => '24AAACR5055K1ZD']);
    $this->far = $this->party('Walk in MH', 'customer', '27');
    $this->near = $this->party('Walk in GJ');
    $this->sup = $this->party('Supplier', 'supplier');
    $this->sup->update(['gstin' => '24AABCT1332L1ZK']);
    $this->sell = fn (T $type, $party, string $date, array $items, array $more = []) => $this->voucher($type, [
        'date' => $date, 'party_ledger_id' => $party->id, 'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'qty' => $i[1], 'rate' => $i[2]], $items),
    ] + $more);
    $this->run = fn (string $key, array $f = []) => ReportRegistry::make($key)->run($f + ['return_month' => '2026-11']);
    $this->file = function (string $key, array $f = []): array {
        $report = ReportRegistry::make($key);
        assert($report instanceof PortalFileReport);

        return json_decode($report->portalFile($f + ['return_month' => '2026-11'])['json'], true, flags: JSON_THROW_ON_ERROR);
    };
});

function salesOfNovember($t): void
{
    ($t->sell)(T::Sales, $t->b2b, '2026-11-02', [[$t->widget, '10', '100'], [$t->free, '2', '50']]);
    $t->large = ($t->sell)(T::Sales, $t->far, '2026-11-03', [[$t->widget, '500', '250']]);
    ($t->sell)(T::Sales, $t->far, '2026-11-04', [[$t->widget, '1', '100.55']]);
    $t->small = ($t->sell)(T::Sales, $t->near, '2026-11-05', [[$t->widget, '4', '100']]);
    ($t->sell)(T::CreditNote, $t->near, '2026-11-06', [[$t->widget, '1', '100']], ['original_voucher_id' => $t->small->id, 'reason' => 'Return']);
    ($t->sell)(T::CreditNote, $t->far, '2026-11-07', [[$t->widget, '10', '250']], ['original_voucher_id' => $t->large->id, 'reason' => 'Return']);
    ($t->sell)(T::CreditNote, $t->b2b, '2026-11-08', [[$t->widget, '1', '100']], ['reason' => 'Return']);
}

it('puts every bill in its GSTR-1 table and writes the portal file', function () {
    salesOfNovember($this);
    $json = ($this->file)('gstr-1');

    expect($json['gstin'])->toBe('24AAACC1206D1ZM')->and($json['fp'])->toBe('112026')
        ->and($json['b2b'])->toHaveCount(1)->and($json['b2b'][0]['ctin'])->toBe('24AAACR5055K1ZD')
        ->and($json['b2b'][0]['inv'][0])->toMatchArray(['idt' => '02-11-2026', 'val' => 1280, 'pos' => '24', 'rchrg' => 'N', 'inv_typ' => 'R'])
        ->and($json['b2b'][0]['inv'][0]['itms'])->toBe([['num' => 1801, 'itm_det' => ['txval' => 1000, 'rt' => 18, 'camt' => 90, 'samt' => 90, 'csamt' => 0]]])
        ->and($json['b2cl'])->toHaveCount(1)->and($json['b2cl'][0]['pos'])->toBe('27')
        ->and($json['b2cl'][0]['inv'][0]['itms'][0]['itm_det'])->toBe(['txval' => 125000, 'rt' => 18, 'iamt' => 22500, 'csamt' => 0])
        ->and($json['b2cs'])->toBe([
            ['sply_ty' => 'INTRA', 'pos' => '24', 'typ' => 'OE', 'rt' => 18, 'txval' => 300, 'camt' => 27, 'samt' => 27, 'csamt' => 0],
            ['sply_ty' => 'INTER', 'pos' => '27', 'typ' => 'OE', 'rt' => 18, 'txval' => 100.55, 'iamt' => 18.1, 'csamt' => 0],
        ])
        ->and($json['cdnr'][0]['nt'][0])->toMatchArray(['ntty' => 'C', 'nt_dt' => '08-11-2026', 'val' => 118])
        ->and($json['cdnur'][0])->toMatchArray(['typ' => 'B2CL', 'ntty' => 'C', 'pos' => '27'])
        ->and($json['nil']['inv'])->toBe([['sply_ty' => 'INTRAB2B', 'expt_amt' => 0, 'nil_amt' => 100, 'ngsup_amt' => 0]])
        ->and(collect($json['hsn']['hsn_b2b'])->firstWhere('hsn_sc', '8471'))->toMatchArray(['uqc' => 'PCS', 'qty' => 9, 'txval' => 900, 'camt' => 81])
        ->and($json['doc_issue']['doc_det'][0]['docs'][0])->toMatchArray(['totnum' => 4, 'cancel' => 0, 'net_issue' => 4]);

    [$rows, $meta] = ($this->run)('gstr-1');
    expect(array_column($rows, 'count', 'return_table'))->toMatchArray(['b2b' => '1', 'b2cl' => '1', 'b2cs' => '2', 'cdnr' => '1', 'cdnur' => '1', 'docs' => '7'])
        ->and($meta['period_label'])->toBe('November 2026')
        ->and($meta['notes'])->toHaveCount(1)->and($meta['notes'][0])->toContain('No HSN/SAC code');
    // The return ties to the sales ledger: 1000 + 100 + 125000 + 100.55 + 400 less notes of 100 + 2500 + 100.
    expect($meta['totals']['taxable'])->toBe('123900.55');
});

it('leaves the cancelled bill out and counts its number', function () {
    $first = ($this->sell)(T::Sales, $this->near, '2026-11-02', [[$this->widget, '1', '100']]);
    $wrong = ($this->sell)(T::Sales, $this->near, '2026-11-03', [[$this->widget, '5', '100']]);
    $last = ($this->sell)(T::Sales, $this->near, '2026-11-04', [[$this->widget, '2', '100']]);
    app(VoucherService::class)->cancel($wrong, 'Wrong', null);
    [$rows, $meta] = ($this->run)('gstr-1', ['return_table' => 'docs']);
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['from' => $first->voucher_number, 'to' => $last->voucher_number, 'total' => 3, 'cancelled' => 1, 'net' => 2])
        ->and($meta['totals'])->toBe(['total' => '3', 'cancelled' => '1', 'net' => '2'])
        ->and(($this->run)('gstr-1', ['return_table' => 'b2cs'])[1]['totals']['taxable'])->toBe('300.00');
});

it('sends only registered bills in the IFF and skips them in the quarterly return', function () {
    ($this->sell)(T::Sales, $this->b2b, '2026-10-02', [[$this->widget, '1', '100']]);
    ($this->sell)(T::Sales, $this->near, '2026-10-02', [[$this->widget, '2', '100']]);
    ($this->sell)(T::Sales, $this->b2b, '2026-12-02', [[$this->widget, '3', '100']]);

    $iff = ($this->file)('gstr-1', ['return_month' => '2026-10', 'return_type' => 'iff']);
    expect(array_keys($iff))->toBe(['gstin', 'fp', 'version', 'hash', 'b2b'])->and($iff['b2b'][0]['inv'])->toHaveCount(1);

    $after = ($this->file)('gstr-1', ['return_month' => '2026-12', 'return_type' => 'quarterly_iff']);
    expect($after['fp'])->toBe('122026')->and($after['b2b'][0]['inv'])->toHaveCount(1)->and($after['b2b'][0]['inv'][0]['idt'])->toBe('02-12-2026')
        ->and($after['b2cs'][0]['txval'])->toBe(200);
    expect(($this->file)('gstr-1', ['return_month' => '2026-12', 'return_type' => 'quarterly'])['b2b'][0]['inv'])->toHaveCount(2);

    expect(fn () => ReturnPeriod::make('2026-12', 'iff'))->toThrow(DomainException::class);
});

it('works out GSTR-3B with the credit used in the order of the law', function () {
    salesOfNovember($this);
    $mh = $this->party('MH Supplier', 'supplier', '27');
    ($this->sell)(T::Purchase, $mh, '2026-11-10', [[$this->widget, '1000', '100']], ['reference_no' => 'A1']); // IGST 18000
    ($this->sell)(T::Purchase, $this->sup, '2026-11-11', [[$this->widget, '10', '100']], ['reference_no' => 'A2']); // 90 + 90
    $rent = Ledger::query()->create(['name' => 'Club', 'group_id' => AccountGroup::idForKey('indirect_expenses')]);
    $this->voucher(T::GstExpense, ['date' => '2026-11-12', 'party_ledger_id' => $this->sup->id, 'itc_eligible' => false, 'items' => [['ledger_id' => $rent->id, 'amount' => '1000', 'gst_rate' => '18']]]);

    [$rows, $meta] = ($this->run)('gstr-3b');
    $of = fn (string $name): array => collect($rows)->firstWhere('name', $name);
    // Output: IGST 22500 + 18.10 - 450 = 22068.10; CGST = SGST = 90 + 36 - 9 - 9 = 108.
    expect($rows[1])->toMatchArray(['table' => '3.1(a)', 'taxable' => '123800.55', 'igst' => '22068.10', 'cgst' => '108.00', 'sgst' => '108.00'])
        ->and($of('Nil rated and exempt sales'))->toMatchArray(['taxable' => '100.00'])
        ->and($of('Place of supply 27-Maharashtra'))->toMatchArray(['taxable' => '122600.55', 'igst' => '22068.10'])
        ->and($of('All other ITC'))->toMatchArray(['igst' => '18000.00', 'cgst' => '180.00', 'sgst' => '180.00'])
        ->and($of('Taken back: ITC that can not be claimed'))->toMatchArray(['igst' => '0.00', 'cgst' => '90.00'])
        ->and($of('Net ITC'))->toMatchArray(['igst' => '18000.00', 'cgst' => '90.00', 'sgst' => '90.00'])
        ->and($of('Paid with IGST credit'))->toMatchArray(['igst' => '18000.00', 'cgst' => '0.00'])
        ->and($of('To pay in cash'))->toMatchArray(['igst' => '4068.10', 'cgst' => '18.00', 'sgst' => '18.00'])
        ->and($meta['totals'])->toBe(['output_tax' => '22284.10', 'net_itc' => '18180.00', 'cash_to_pay' => '4104.10']);

    $json = ($this->file)('gstr-3b');
    expect($json['sup_details']['osup_det'])->toBe(['txval' => 123800.55, 'iamt' => 22068.1, 'camt' => 108, 'samt' => 108, 'csamt' => 0])
        ->and($json['inter_sup']['unreg_details'])->toBe([['pos' => '27', 'txval' => 122600.55, 'iamt' => 22068.1]])
        ->and($json['itc_elg']['itc_rev'][0])->toMatchArray(['ty' => 'RUL', 'camt' => 90]);
});

it('uses left over IGST credit where the own credit is short', function () {
    ($this->sell)(T::Sales, $this->near, '2026-11-05', [[$this->widget, '10', '100']]); // 90 + 90
    $mh = $this->party('MH Supplier', 'supplier', '27');
    ($this->sell)(T::Purchase, $mh, '2026-11-10', [[$this->widget, '10', '50']], ['reference_no' => 'A1']); // IGST 90
    [$rows] = ($this->run)('gstr-3b');
    $of = fn (string $name): array => collect($rows)->firstWhere('name', $name);
    expect($of('Paid with IGST credit'))->toMatchArray(['cgst' => '90.00', 'sgst' => '0.00'])->and($of('To pay in cash'))->toMatchArray(['cgst' => '0.00', 'sgst' => '90.00']);
});

function gstr2b(string $month = '112026', string $gstin = '24AAACC1206D1ZM', array $inv = [], array $notes = []): string
{
    return (string) json_encode(['chksum' => 'x', 'data' => ['gstin' => $gstin, 'rtnprd' => $month, 'version' => '1.0', 'docdata' => [
        'b2b' => [['ctin' => '24AABCT1332L1ZK', 'trdnm' => 'Supplier, 1.5 Ltd "A"', 'supprd' => $month, 'inv' => $inv]],
        'cdnr' => $notes === [] ? [] : [['ctin' => '24AABCT1332L1ZK', 'trdnm' => 'Supplier', 'nt' => $notes]],
    ]]]);
}

it('compares GSTR-2B with the purchases', function () {
    $buy = fn (string $ref, string $qty, string $date = '2026-11-10') => ($this->sell)(T::Purchase, $this->sup, $date, [[$this->widget, $qty, '100']], $ref === '' ? [] : ['reference_no' => $ref]);
    $bill = fn (string $no, float|int $tax, float $taxable, string $itc = 'Y') => ['inum' => $no, 'dt' => '09-11-2026', 'val' => $taxable + 2 * $tax, 'txval' => $taxable, 'cgst' => $tax, 'sgst' => $tax, 'igst' => 0, 'cess' => 0, 'pos' => '24', 'rev' => 'N', 'itcavl' => $itc, 'typ' => 'R'];
    $ok = $buy('INV-0012/26', '10');
    $wrong = $buy('13', '20');
    $noNumber = $buy('ZZ', '3');
    $missing = $buy('99', '5');
    $this->sell->__invoke(T::DebitNote, $this->sup, '2026-11-15', [[$this->widget, '1', '100']], ['original_voucher_id' => $ok->id, 'reason' => 'Return']);

    $files = app(GstStatementFile::class);
    $s = $files->store($this->company, '2b', gstr2b(inv: [$bill('inv 12/26', 90, 1000.40), $bill('13', 90, 1000), $bill('A-77', 27, 300), $bill('500', 45.55, 506.11, 'N')],
        notes: [['ntnum' => 'CN5', 'typ' => 'C', 'dt' => '16-11-2026', 'val' => 118, 'txval' => 100, 'cgst' => 9, 'sgst' => 9, 'igst' => 0, 'cess' => 0]]), 'nov.json');
    expect($s->month)->toBe('2026-11')->and($s->lines()->count())->toBe(5)->and($s->lines()->where('doc_no', '500')->sole()->taxable)->toBe('506.11')
        ->and($s->lines()->first()->supplier_name)->toBe('Supplier, 1.5 Ltd "A"');

    [$rows, $meta] = ($this->run)('gstr-2b');
    $by = collect($rows)->keyBy('bill_no');
    expect($by['inv 12/26'])->toMatchArray(['status' => GstStatementMatcher::MATCHED, 'voucher_id' => $ok->id, 'portal_tax' => '180.00', 'difference' => '0.00', 'itc' => 'Yes'])
        ->and($by['13'])->toMatchArray(['status' => GstStatementMatcher::DIFFERS, 'voucher_id' => $wrong->id, 'portal_tax' => '180.00', 'books_tax' => '360.00', 'difference' => '-180.00'])
        ->and($by['A-77'])->toMatchArray(['status' => GstStatementMatcher::MATCHED, 'voucher_id' => $noNumber->id, 'found_by_amount' => true])
        ->and($by['500'])->toMatchArray(['status' => GstStatementMatcher::ONLY_PORTAL, 'voucher_id' => null, 'itc' => 'No'])
        ->and($by['99'])->toMatchArray(['status' => GstStatementMatcher::ONLY_BOOKS, 'voucher_id' => $missing->id, 'portal_tax' => null, 'books_tax' => '90.00'])
        ->and($by['CN5'])->toMatchArray(['status' => GstStatementMatcher::MATCHED, 'portal_tax' => '-18.00'])
        ->and($meta['totals']['portal_tax'])->toBe('487.10')->and($meta['notes'][0])->toContain('3 matched');
    expect(($this->run)('gstr-2b', ['match' => 'differs'])[0])->toHaveCount(1);

    // The supplier filed it a month later: it is no longer missing, and a new file for a month replaces the first.
    $files->store($this->company, '2b', gstr2b('122026', inv: [$bill('99', 45, 500)]), 'dec.json');
    expect(collect(($this->run)('gstr-2b')[0])->pluck('status'))->not->toContain(GstStatementMatcher::ONLY_BOOKS)
        ->and(($this->run)('gstr-2b', ['return_month' => '2026-12'])[0][0])->toMatchArray(['status' => GstStatementMatcher::MATCHED, 'voucher_id' => $missing->id]);
    $files->store($this->company, '2b', gstr2b('122026', inv: []), 'dec2.json');
    expect(GstStatement::query()->where('month', '2026-12')->sole()->lines()->count())->toBe(0);
});

it('reads GSTR-2A with its tax per rate', function () {
    ($this->sell)(T::Purchase, $this->sup, '2026-11-10', [[$this->widget, '10', '100']], ['reference_no' => '7']);
    $json = json_encode(['gstin' => '24AAACC1206D1ZM', 'fp' => '112026', 'b2b' => [['ctin' => '24AABCT1332L1ZK', 'cfs' => 'Y', 'inv' => [
        ['inum' => '007', 'idt' => '09-11-2026', 'val' => 1180, 'pos' => '24', 'rchrg' => 'N', 'itms' => [['num' => 1, 'itm_det' => ['txval' => 400.5, 'rt' => 18, 'camt' => 36, 'samt' => 36]], ['num' => 2, 'itm_det' => ['txval' => 599.5, 'rt' => 18, 'camt' => 54, 'samt' => 54]]]],
    ]]]]);
    app(GstStatementFile::class)->store($this->company, '2a', (string) $json, 'a.json');
    expect(($this->run)('gstr-2a')[0])->toHaveCount(1)->and(($this->run)('gstr-2a')[0][0])->toMatchArray(['status' => GstStatementMatcher::MATCHED, 'supplier' => 'Supplier', 'portal_taxable' => '1000.00']);
});

it('refuses other files with a clear reason', function () {
    $files = app(GstStatementFile::class);
    foreach (['hello', '[]', '{"a":1}'] as $bad) {
        expect(fn () => $files->store($this->company, '2b', $bad, 'x.json'))->toThrow(DomainException::class, 'not a GSTR-2A or GSTR-2B file');
    }
    expect(fn () => $files->store($this->company, '2a', gstr2b(), 'x.json'))->toThrow(DomainException::class, 'This file is GSTR-2B')
        ->and(fn () => $files->store($this->company, '2b', gstr2b(gstin: '27AAACR5055K1Z7'), 'x.json'))->toThrow(DomainException::class, 'This file is of GSTIN');
});

it('serves the returns and files over the API, only for the own company', function () {
    salesOfNovember($this);
    Sanctum::actingAs($this->user);
    $base = '/api/v1/companies/'.$this->company->id;
    $this->getJson($base.'/reports/gstr-1?return_month=2026-11&return_table=b2b')->assertOk()->assertJsonPath('data.0.rate_label', '18%')->assertJsonPath('meta.totals.value', '1280.00');
    $this->get($base.'/reports/gstr-1?return_month=2026-11&export=json')->assertOk()->assertDownload('GSTR1_24AAACC1206D1ZM_112026.json');
    $this->get($base.'/reports/gstr-3b?return_month=2026-11&export=pdf')->assertOk();
    $this->get($base.'/reports/gstr-3b?return_month=2026-11&export=xlsx')->assertOk();
    $this->get($base.'/reports/sales-register?export=json')->assertNotFound();
    $this->getJson($base.'/reports/gstr-1?return_month=2026-13')->assertUnprocessable();
    $this->getJson($base.'/reports/gstr-1?return_month=2026-12&return_type=iff')->assertUnprocessable();

    $this->postJson($base.'/gst-statements', ['kind' => '2b', 'file' => UploadedFile::fake()->createWithContent('n.json', gstr2b())])->assertCreated()->assertJsonPath('data.month', '2026-11');
    $id = $this->getJson($base.'/gst-statements')->assertOk()->assertJsonPath('meta.totals.count', 1)->json('data.0.id');

    $other = $this->makeUser();
    $theirs = $this->makeCompany($other);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($other);
    $this->getJson($base.'/gst-statements')->assertNotFound();
    $this->deleteJson('/api/v1/companies/'.$theirs->id.'/gst-statements/'.$id)->assertNotFound();
    $this->getJson('/api/v1/companies/'.$theirs->id.'/gst-statements')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/companies/'.$theirs->id.'/reports/gstr-1')->assertUnprocessable()->assertJsonPath('code', 'COMPANY_WITHOUT_GSTIN');

    Sanctum::actingAs($this->user);
    $this->deleteJson($base.'/gst-statements/'.$id)->assertNoContent();
});

it('shows the returns on the web and takes the portal file', function () {
    salesOfNovember($this);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    foreach (['gstr-1' => 'B2B invoices (4A)', 'gstr-3b' => 'Net ITC', 'gstr-2a' => 'Upload GSTR-2A file', 'gstr-2b' => 'Upload GSTR-2B file'] as $key => $text) {
        $this->get(GstReports::getUrl(['report' => $key, 'return_month' => '2026-11']))->assertOk()->assertSee($text);
    }
    Livewire::withQueryParams(['report' => 'gstr-2b'])->test(GstReports::class)
        ->callAction('uploadStatement', ['file' => UploadedFile::fake()->createWithContent('n.json', gstr2b(inv: [['inum' => '1', 'dt' => '09-11-2026', 'val' => 118, 'txval' => 100, 'cgst' => 9, 'sgst' => 9]]))])
        ->assertHasNoActionErrors()->assertSet('return_month', '2026-11')->assertSee('Not in books');
    $this->get(route('filament.app.report.export', ['tenant' => $this->company, 'key' => 'gstr-1', 'format' => 'json', 'return_month' => '2026-11']))->assertOk()->assertDownload();
});
