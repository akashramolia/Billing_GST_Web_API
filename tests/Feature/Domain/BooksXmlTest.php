<?php

declare(strict_types=1);

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Export\BooksXml;
use App\Domain\Import\BooksXmlImporter;
use App\Domain\Inventory\FifoStockService;
use App\Enums\VoucherType as T;
use App\Filament\App\Pages\ExportXml;
use App\Filament\App\Pages\ImportSalesXml;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\Unit;
use App\Models\Voucher;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Every kind of entry and master, out as XML and in again (modules 20 and 21, T-272). */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
});

function booksLedger(string $name, string $group, array $more = []): Ledger
{
    return Ledger::query()->create(['name' => $name, 'group_id' => AccountGroup::query()->where('system_key', $group)->value('id')] + $more);
}

/** One entry of every kind, in the company that is open. */
function fillBooks(): void
{
    $t = test();
    $category = ProductCategory::query()->create(['name' => 'Furniture']);
    $chair = $t->product('Chair & "Stool"', '18', '100', '40');
    $chair->update(['category_id' => $category->id, 'hsn_sac' => '940130']);
    $wood = $t->product('Wood', '12', '50', '10');
    $kg = Unit::query()->where('code', 'KG')->firstOrFail();
    $wood->update(['unit_id' => $kg->id]);
    $client = $t->party('Ravi & Sons');
    $client->update(['opening_balance' => '500', 'opening_type' => 'dr', 'credit_days' => 15, 'mobile' => '9876543210']);
    $far = $t->party('Mumbai Mart', 'customer', '27');
    $supplier = $t->party('Timber Co', 'supplier');
    $parent = AccountGroup::query()->create(['name' => 'Office costs', 'parent_id' => AccountGroup::query()->where('system_key', 'indirect_expenses')->value('id'), 'nature' => 'expense']);
    $rent = Ledger::query()->create(['name' => 'Office rent', 'group_id' => $parent->id]);
    $laptop = booksLedger('Laptop', 'fixed_assets');
    $bank = booksLedger('HDFC Bank', 'bank_accounts', ['bank_name' => 'HDFC Bank', 'bank_account_no' => '50100012345678', 'ifsc' => 'HDFC0000001']);
    $cash = Ledger::query()->where('system_key', 'cash')->sole();
    $line = fn (Product $p, string $qty, string $rate, array $more = []) => ['product_id' => $p->id, 'qty' => $qty, 'rate' => $rate] + $more;

    $t->voucher(T::Purchase, ['date' => '2026-05-01', 'party_ledger_id' => $supplier->id, 'reference_no' => 'T-55', 'items' => [$line($wood, '20', '12.5')]]);
    $sale = $t->voucher(T::Sales, ['date' => '2026-05-02', 'party_ledger_id' => $client->id, 'narration' => 'First bill', 'items' => [$line($chair, '3', '99.99', ['discount_pct' => '10']), $line($wood, '2.5', '20')]]);
    $t->voucher(T::Sales, ['date' => '2026-05-03', 'party_ledger_id' => $far->id, 'items' => [$line($chair, '1', '100')]]);
    $t->voucher(T::Sales, ['date' => '2026-05-03', 'cash_bank_ledger_id' => $cash->id, 'billing_name' => 'Walk-in', 'items' => [$line($chair, '1', '100')]]);
    $ref = BillReference::query()->where('voucher_id', $sale->id)->sole();
    $t->voucher(T::Receipt, ['date' => '2026-05-04', 'cash_bank_ledger_id' => $bank->id, 'payment_mode' => 'upi', 'items' => [['ledger_id' => $client->id, 'amount' => '100', 'allocations' => [['type' => 'against', 'bill_reference_id' => $ref->id, 'amount' => '100']]]]]);
    $t->voucher(T::Payment, ['date' => '2026-05-05', 'cash_bank_ledger_id' => $bank->id, 'payment_mode' => 'neft', 'items' => [['ledger_id' => $supplier->id, 'amount' => '50.55']]]);
    $t->voucher(T::Journal, ['date' => '2026-05-06', 'items' => [['ledger_id' => $rent->id, 'dr_cr' => 'dr', 'amount' => '70'], ['ledger_id' => $supplier->id, 'dr_cr' => 'cr', 'amount' => '70']]]);
    $t->voucher(T::CreditNote, ['date' => '2026-05-07', 'party_ledger_id' => $client->id, 'original_voucher_id' => $sale->id, 'reason' => 'Sales return', 'items' => [$line($chair, '1', '99.99')]]);
    $t->voucher(T::DebitNote, ['date' => '2026-05-08', 'party_ledger_id' => $supplier->id, 'reason' => 'Purchase return', 'items' => [$line($wood, '1', '12.5')]]);
    $t->voucher(T::DeliveryChallan, ['date' => '2026-05-09', 'party_ledger_id' => $client->id, 'items' => [$line($chair, '2', '100')]]);
    $t->voucher(T::PurchaseChallan, ['date' => '2026-05-09', 'party_ledger_id' => $supplier->id, 'reference_no' => 'CH-1', 'items' => [$line($wood, '4', '12')]]);
    $t->voucher(T::Proforma, ['date' => '2026-05-10', 'party_ledger_id' => $client->id, 'items' => [$line($chair, '9', '100')]]);
    $t->voucher(T::StockJournal, ['date' => '2026-05-11', 'reason' => 'Production', 'items' => [
        ['product_id' => $wood->id, 'qty' => '5', 'direction' => 'out'], ['product_id' => $chair->id, 'qty' => '1', 'rate' => '60', 'direction' => 'in'],
    ]]);
    $t->voucher(T::GstExpense, ['date' => '2026-05-12', 'party_ledger_id' => $supplier->id, 'reference_no' => 'R-1', 'items' => [['ledger_id' => $rent->id, 'amount' => '1000', 'gst_rate' => '18']]]);
    $t->voucher(T::AssetPurchase, ['date' => '2026-05-13', 'party_ledger_id' => $supplier->id, 'reference_no' => 'D-1', 'items' => [['ledger_id' => $laptop->id, 'amount' => '50000', 'gst_rate' => '18']]]);
    $cancelled = $t->voucher(T::Journal, ['date' => '2026-05-14', 'items' => [['ledger_id' => $rent->id, 'dr_cr' => 'dr', 'amount' => '7'], ['ledger_id' => $cash->id, 'dr_cr' => 'cr', 'amount' => '7']]]);
    app(VoucherService::class)->cancel($cancelled, 'Wrong', $t->user);
}

function booksFile(Company $company, ?array $types = null, bool $masters = true, bool $openings = true, bool $own = false): string
{
    $path = app(BooksXml::class)->write($company, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2027-03-31'), $types ?? T::cases(), $masters, $openings, $own);

    return tap((string) file_get_contents($path), fn () => unlink($path));
}

function booksImport(string $bytes, string $mode = 'valid_only', array $summary = ['openings' => true]): Import
{
    $path = 'imports/'.bin2hex(random_bytes(6)).'.xml';
    Storage::disk('local')->put($path, $bytes);
    $import = Import::query()->create(['user_id' => test()->user->id, 'type' => BooksXmlImporter::TYPE, 'file_path' => $path, 'mode' => $mode, 'status' => 'pending', 'summary' => $summary]);

    return app(BooksXmlImporter::class)->validate($import);
}

/** @return array<string, string> closing balance of every ledger that has one, by name */
function booksBalances(): array
{
    $names = Ledger::withTrashed()->pluck('name', 'id');

    return collect(app(LedgerBalances::class)->closing())->reject(fn ($b) => $b->isZero())->mapWithKeys(fn ($b, $id) => [$names[$id] => (string) $b])->sortKeys()->all();
}

/** @return array<string, string> */
function booksStock(): array
{
    return Product::query()->where('type', '!=', Product::TYPE_SERVICE)->orderBy('name')->get()->mapWithKeys(fn (Product $p) => [$p->name => (string) app(FifoStockService::class)->qtyOnHand($p)])->all();
}

it('takes every kind of entry and master to another company with the same balances and stock', function (bool $own) {
    fillBooks();
    [$balances, $stock] = [booksBalances(), booksStock()];
    $numbers = Voucher::query()->posted()->pluck('voucher_number')->sort()->values()->all();
    $file = booksFile($this->company, own: $own);
    expect($file)->toStartWith("\xFF\xFE");

    $this->makeCompany($this->user, '24', ['name' => 'Second Co']);
    $before = [Ledger::query()->count(), Product::query()->count(), AccountGroup::query()->count()];
    $import = booksImport($file);

    expect($import->errors)->toBe([])->and($import->summary['invalid'])->toBe(0)
        // The check saves nothing.
        ->and(Voucher::query()->count())->toBe(0)->and([Ledger::query()->count(), Product::query()->count(), AccountGroup::query()->count()])->toBe($before)
        ->and(TallyConnection::query()->count())->toBe(0);

    app(BooksXmlImporter::class)->commit($import, $this->user);
    expect($import->status)->toBe('committed')->and(booksBalances())->toBe($balances)->and(booksStock())->toBe($stock)
        ->and(Voucher::query()->pluck('voucher_number')->sort()->values()->all())->toBe($numbers)
        ->and(TallyConnection::query()->withoutGlobalScopes()->count())->toBe(0)->and(TallyLink::query()->withoutGlobalScopes()->count())->toBe(0);
    foreach ([[T::DeliveryChallan, 1], [T::PurchaseChallan, 1], [T::Proforma, 1], [T::StockJournal, 1], [T::Sales, 3], [T::Purchase, 3], [T::CreditNote, 1], [T::DebitNote, 1], [T::Receipt, 1], [T::Payment, 1], [T::Journal, 1]] as [$type, $n]) {
        expect(Voucher::query()->ofType($type)->count())->toBe($n, $type->value);
    }
    $chair = Product::query()->where('name', 'Chair & "Stool"')->sole();
    expect($chair->hsn_sac)->toBe('940130')->and($chair->category?->name)->toBe('Furniture');
    $ravi = Ledger::query()->where('name', 'Ravi & Sons')->sole();
    expect($ravi->credit_days)->toBe(15)->and($ravi->mobile)->toBe('9876543210')->and(Money::str($ravi->opening_balance))->toBe('500.00');
    expect(Ledger::query()->where('name', 'Office rent')->sole()->group?->name)->toBe('Office costs')
        ->and(Ledger::query()->where('name', 'HDFC Bank')->sole()->bank_account_no)->toBe('50100012345678');

    // The same file again changes nothing.
    $again = booksImport($file);
    expect($again->summary['valid'])->toBe(0)->and($again->summary['invalid'])->toBe(0);
    app(BooksXmlImporter::class)->commit($again, $this->user);
    expect(booksBalances())->toBe($balances)->and(booksStock())->toBe($stock);
})->with(['usual voucher types' => false, 'own voucher types' => true]);

it('knows its own entries when a company imports its own file', function () {
    fillBooks();
    $balances = booksBalances();
    $import = booksImport(booksFile($this->company));
    expect($import->summary['valid'])->toBe(0)->and($import->summary['invalid'])->toBe(0)->and($import->summary['existing'])->toBeGreaterThan(15);
    app(BooksXmlImporter::class)->commit($import, $this->user);
    expect(booksBalances())->toBe($balances);
});

it('adds only what is certain when the file has entries without masters', function () {
    $v = fn (string $type, string $no, array $ledgers, ?string $party = null) => '<VOUCHER VCHTYPE="'.$type.'"><DATE>20260501</DATE><VOUCHERTYPENAME>'.$type.'</VOUCHERTYPENAME><VOUCHERNUMBER>'.$no.'</VOUCHERNUMBER>'
        .($party !== null ? '<PARTYLEDGERNAME>'.$party.'</PARTYLEDGERNAME>' : '')
        .collect($ledgers)->map(fn (string $a, string $l) => '<ALLLEDGERENTRIES.LIST><LEDGERNAME>'.$l.'</LEDGERNAME><ISPARTYLEDGER>'.($l === $party ? 'Yes' : 'No').'</ISPARTYLEDGER><AMOUNT>'.$a.'</AMOUNT></ALLLEDGERENTRIES.LIST>')->implode('').'</VOUCHER>';
    $file = '<ENVELOPE><BODY><IMPORTDATA><REQUESTDATA><TALLYMESSAGE>'
        .$v('Payment', '1', ['Shop Expense' => '-100', 'Cash' => '100'])
        .$v('Receipt', '2', ['Cash' => '-40', 'Asha Stores' => '40'], 'Asha Stores')
        .$v('Contra', '3', ['Cash' => '-10', 'Cash ' => '10'])
        .$v('Attendance', '4', ['Cash' => '-10'])
        .$v('Journal', '5', ['Cash' => '-10', 'Sales' => '9'])
        .'</TALLYMESSAGE></REQUESTDATA></IMPORTDATA></BODY></ENVELOPE>';
    $import = booksImport($file);
    $rows = collect($import->summary['preview'])->where('row', '>', 0)->keyBy('number');
    expect($rows['1']['status'])->toBe('Has problems')->and($rows['1']['notes'])->toContain('Shop Expense')->toContain('Export the masters too')
        ->and($rows['4']['status'])->toBe('Left out')->and($rows['5']['notes'])->toContain('do not match');

    $import->mode = 'all_or_nothing';
    expect(fn () => app(BooksXmlImporter::class)->commit($import, $this->user))->toThrow(DomainException::class, 'nothing was imported')
        ->and(Voucher::query()->count())->toBe(0);
});

it('reports a sale that has no stock and saves the rest', function () {
    fillBooks();
    $file = booksFile($this->company, [T::Sales, T::Receipt], masters: false);
    $this->makeCompany($this->user, '24', ['name' => 'No Stock Co']);
    $import = booksImport($file);
    $kinds = collect($import->summary['kinds'])->keyBy('kind');
    expect($kinds['Sales']['problems'])->toBe(3)->and($kinds['Receipt']['ready'])->toBe(1)
        ->and(collect($import->errors)->pluck('message')->implode(' '))->toContain('Insufficient stock');
});

it('refuses other files, a synced company and an empty choice', function () {
    expect(fn () => booksImport('not xml'))->toThrow(DomainException::class, 'could not be read')
        ->and(fn () => booksImport('<ENVELOPE><BODY/></ENVELOPE>'))->toThrow(DomainException::class, 'No ledgers')
        ->and(fn () => booksImport('<!DOCTYPE x [<!ENTITY a "b">]><ENVELOPE>&a;</ENVELOPE>'))->toThrow(DomainException::class, 'could not be read');
});

it('works through the API and never reaches another company', function () {
    fillBooks();
    Sanctum::actingAs($this->user);
    $base = "/api/v1/companies/{$this->company->id}";
    $this->getJson("{$base}/exports/books-xml")->assertStatus(422);
    $this->getJson("{$base}/exports/books-xml?types[]=wrong&from=2026-04-01&to=2026-05-01")->assertStatus(422);
    $this->getJson("{$base}/exports/books-xml?types[]=sales&from=2026-08-01&to=2026-08-02")->assertStatus(422);
    $res = $this->get("{$base}/exports/books-xml?types[]=receipt&types[]=payment&from=2026-04-01&to=2027-03-31")->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('Books-XML-ABC-Traders-2026-04-01-to-2027-03-31.xml');
    $file = $res->streamedContent();

    $second = $this->makeCompany($this->user, '24', ['name' => 'Second Co']);
    $id = $this->post("/api/v1/companies/{$second->id}/imports", ['type' => 'books_xml', 'file' => UploadedFile::fake()->createWithContent('all.xml', $file)], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.summary.invalid', 0)->json('data.id');
    $this->postJson("{$base}/imports/{$id}/commit")->assertNotFound();
    $this->postJson("/api/v1/companies/{$second->id}/imports/{$id}/commit")->assertOk()->assertJsonPath('data.status', 'committed');
    app(CurrentCompany::class)->set($second);
    expect(Voucher::query()->count())->toBe(2);
});

it('exports and imports from the web pages', function () {
    fillBooks();
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    Livewire::test(ExportXml::class)->assertSee('Kinds of entries')->call('download')->assertFileDownloaded('Books-XML-ABC-Traders-2026-04-01-to-2027-03-31.xml');
    Livewire::test(ExportXml::class)->set('data.types', [])->call('download')->assertFileDownloaded('Masters-XML-ABC-Traders.xml');

    $file = booksFile($this->company);
    $second = $this->makeCompany($this->user, '24', ['name' => 'Second Co']);
    Filament::setTenant($second);
    Livewire::test(ImportSalesXml::class)->set('data.file', [UploadedFile::fake()->createWithContent('all.xml', $file)])->call('check')
        ->assertSee('0 with problems')->assertSee('Import what is ready')->call('importNow')->assertNotified()->assertSee('Imported 15 entries');
});
