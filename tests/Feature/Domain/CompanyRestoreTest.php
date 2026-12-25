<?php

declare(strict_types=1);

use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Accounting\VoucherService;
use App\Domain\Backup\CompanyBackup;
use App\Domain\Backup\CompanyRestore;
use App\Domain\Exceptions\DomainException;
use App\Domain\Reports\ReportRegistry;
use App\Enums\VoucherType as T;
use App\Filament\App\Pages\RestoreCompany as RestorePage;
use App\Filament\App\Pages\YearlyBackup;
use App\Jobs\RestoreCompany as RestoreJob;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Export;
use App\Models\FinancialYear;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** Yearly backup, company restore and yearly restore (module 20, T-244). */
beforeEach(function () {
    Storage::fake('local');
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    app(CompanyProvisioner::class)->createFinancialYear($this->company, CarbonImmutable::parse('2027-04-01'));
    $this->cust = $this->party('Cust');
    $this->cust->update(['opening_balance' => '250', 'opening_type' => 'dr']);
    $this->sup = $this->party('Sup', 'supplier');
    $this->widget = $this->product('Widget', '18', '10', '40');
    $this->book = $this->product('Book', '5', '5', '20');
    $line = fn ($p, $q, $r) => [['product_id' => $p->id, 'qty' => $q, 'rate' => $r]];
    // First year.
    $this->voucher(T::Purchase, ['date' => '2026-06-01', 'party_ledger_id' => $this->sup->id, 'reference_no' => 'S1', 'items' => $line($this->widget, '20', '55.35')], $this->user);
    $this->old = $this->voucher(T::Sales, ['date' => '2026-07-01', 'party_ledger_id' => $this->cust->id, 'items' => $line($this->widget, '12', '100')], $this->user);
    $this->challan = $this->voucher(T::DeliveryChallan, ['date' => '2027-03-20', 'party_ledger_id' => $this->cust->id, 'items' => $line($this->widget, '3', '100')]);
    // Second year: a bill for the challan, more sales, a return, and a receipt against bills of both years.
    $this->new = $this->voucher(T::Sales, ['date' => '2027-04-01', 'party_ledger_id' => $this->cust->id, 'source_voucher_ids' => [$this->challan->id], 'items' => $line($this->widget, '3', '100')], $this->user);
    $this->voucher(T::Sales, ['date' => '2027-05-01', 'party_ledger_id' => $this->cust->id, 'items' => $line($this->book, '2', '30')]);
    $this->voucher(T::CreditNote, ['date' => '2027-05-05', 'party_ledger_id' => $this->cust->id, 'original_voucher_id' => $this->new->id, 'reason' => 'Return', 'items' => $line($this->widget, '1', '100')]);
    $bill = fn (Voucher $v) => BillReference::query()->where('voucher_id', $v->id)->sole()->id;
    $cash = Ledger::query()->where('system_key', 'cash')->sole();
    $this->voucher(T::Receipt, ['date' => '2027-05-10', 'cash_bank_ledger_id' => $cash->id, 'items' => [['ledger_id' => $this->cust->id, 'amount' => '500', 'allocations' => [
        ['type' => 'against', 'bill_reference_id' => $bill($this->old), 'amount' => '300'], ['type' => 'against', 'bill_reference_id' => $bill($this->new), 'amount' => '200'],
    ]]]]);

    $this->reports = function (Company $company, string $from, string $to): array {
        return app(CurrentCompany::class)->runAs($company, function () use ($from, $to): array {
            $out = [];
            foreach (['trial-balance', 'profit-loss', 'balance-sheet', 'stock-current', 'sales-register', 'purchase-register', 'outstanding-customer', 'gst-output-register', 'day-book'] as $key) {
                [$rows, $meta] = ReportRegistry::make($key)->run(['from' => $from, 'to' => $to]);
                // Ids are new; the unallocated part is where bills of earlier years end up in a single year.
                array_walk_recursive($rows, function (&$v, $k) {
                    if (is_string($k) && (str_ends_with($k, 'id') || str_starts_with($k, 'age_') || $k === 'on_account')) {
                        $v = null;
                    }
                });
                $out[$key] = [$rows, array_diff_key($meta['totals'], array_flip(['age_0_30', 'age_31_60', 'age_61_90', 'age_90', 'on_account']))];
            }

            return $out;
        });
    };
    $this->zip = fn (?FinancialYear $year = null): string => Storage::disk('local')->path(app(CompanyBackup::class)->build($this->company, $year));
});

it('restores the whole company with the same reports, beside the old one', function () {
    Storage::disk('local')->put('companies/x/logo.png', 'PNGDATA');
    $this->company->update(['logo_path' => 'companies/x/logo.png', 'settings' => ['default_sales_ledger_id' => $this->cust->id] + $this->company->settings]);
    $before = ($this->reports)($this->company, '2026-04-01', '2027-03-31');
    $after = ($this->reports)($this->company, '2027-04-01', '2028-03-31');

    $new = app(CompanyRestore::class)->restore(($this->zip)(), $this->user, 'Copy');

    expect($new->id)->not->toBe($this->company->id)->and($new->account_id)->toBe($this->user->account_id)->and($new->name)->toBe('Copy')
        ->and(($this->reports)($new, '2026-04-01', '2027-03-31'))->toBe($before)
        ->and(($this->reports)($new, '2027-04-01', '2028-03-31'))->toBe($after)
        ->and(($this->reports)($this->company, '2026-04-01', '2027-03-31'))->toBe($before)
        ->and($new->logo_path)->not->toBe('companies/x/logo.png')->and(Storage::disk('local')->get($new->logo_path))->toBe('PNGDATA');

    app(CurrentCompany::class)->runAs($new, function () use ($new) {
        $cust = Ledger::query()->where('name', 'Cust')->sole();
        expect($new->setting('default_sales_ledger_id'))->toBe($cust->id);
        // Links point inside the new company, and work goes on: next number, edit of an allocated receipt, cancel.
        $bill = Voucher::query()->where('voucher_type', 'sales')->whereDate('date', '2027-04-01')->sole();
        expect($bill->sources()->sole()->voucher_type)->toBe(T::DeliveryChallan)->and($bill->created_by)->toBe($this->user->id);
        $receipt = Voucher::query()->where('voucher_type', 'receipt')->with('items')->sole();
        $ids = array_column($receipt->items[0]->allocations, 'bill_reference_id');
        expect(BillReference::query()->whereIn('id', $ids)->count())->toBe(2);
        $next = $this->voucher(T::Sales, ['date' => '2027-06-01', 'party_ledger_id' => $cust->id, 'items' => [['product_id' => Product::query()->where('name', 'Book')->value('id'), 'qty' => '1', 'rate' => '30']]]);
        expect($next->voucher_number)->toBe('INV/27-28/0003');
        app(VoucherService::class)->cancel($receipt, 'Test', null);
    });
    expect(($this->reports)($this->company, '2027-04-01', '2028-03-31'))->toBe($after);
});

it('restores one year alone with the balances, profit and stock brought in', function () {
    $year = FinancialYear::query()->where('label', '2027-28')->sole();
    $before = ($this->reports)($this->company, '2027-04-01', '2028-03-31');
    $new = app(CompanyRestore::class)->restore(($this->zip)($year), $this->user, 'Year two');

    expect($new->booksBeginDate())->toBe('2027-04-01');
    foreach (($this->reports)($new, '2027-04-01', '2028-03-31') as $key => $report) {
        expect([$key, $report])->toBe([$key, $before[$key]]);
    }
    app(CurrentCompany::class)->runAs($new, function () {
        expect(Voucher::query()->count())->toBe(4)->and(FinancialYear::query()->pluck('label')->all())->toBe(['2027-28'])
            // 250 opening + 1416 of the old bill; the old bill itself is not in this year.
            ->and(Ledger::query()->where('name', 'Cust')->sole()->signedOpening()->__toString())->toBe('1666.00')
            ->and(BillReference::query()->where('ref_type', 'on_account')->sum('amount'))->toEqual('300.00');
    });
});

it('restores the first year alone, with a challan that was billed later open again', function () {
    $year = FinancialYear::query()->where('label', '2026-27')->sole();
    $before = ($this->reports)($this->company, '2026-04-01', '2027-03-31');
    $new = app(CompanyRestore::class)->restore(($this->zip)($year), $this->user, 'Year one');
    expect(($this->reports)($new, '2026-04-01', '2027-03-31'))->toBe($before);
    app(CurrentCompany::class)->runAs($new, function () {
        $challan = Voucher::query()->where('voucher_type', 'delivery_challan')->sole();
        expect($challan->billed_in_id)->toBeNull();
        app(VoucherService::class)->cancel($challan, 'Test', null);
        expect(ReportRegistry::make('stock-current')->run([])[1]['totals'])->not->toBeEmpty();
    });
});

it('refuses a changed file, another ZIP and an old backup', function () {
    $path = ($this->zip)();
    $restore = app(CompanyRestore::class);
    $count = Company::query()->count();

    $changed = new ZipArchive;
    $changed->open($path);
    $changed->addFromString('data/ledgers.ndjson', str_replace('"Cust"', '"Cuzt"', (string) $changed->getFromName('data/ledgers.ndjson')));
    $changed->close();
    expect(fn () => $restore->restore($path, $this->user, 'X'))->toThrow(DomainException::class, 'not a backup file');

    $other = Storage::disk('local')->path('other.zip');
    foreach (['a.txt' => 'not a backup file', 'company.json' => 'made before restore existed'] as $name => $message) {
        $zip = new ZipArchive;
        $zip->open($other, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($name, '{}');
        $zip->close();
        expect(fn () => $restore->read($other))->toThrow(DomainException::class, $message);
    }
    file_put_contents($other, 'hello');
    expect(fn () => $restore->read($other))->toThrow(DomainException::class, 'not a backup file')->and(Company::query()->count())->toBe($count);
});

it('backs up a year and restores over the API, only for the own company', function () {
    Sanctum::actingAs($this->user);
    $base = '/api/v1/companies/'.$this->company->id;
    $year = FinancialYear::query()->where('label', '2027-28')->sole();
    $this->postJson($base.'/backup-export', ['financial_year_id' => 999999])->assertNotFound();
    $id = $this->postJson($base.'/backup-export', ['financial_year_id' => $year->id])->assertStatus(202)->assertJsonPath('data.financial_year_id', $year->id)->json('data.export_id');
    $file = Storage::disk('local')->path((string) Export::query()->findOrFail($id)->file_path); // the test queue runs at once
    expect($file)->toContain('fy-2027-28');

    Queue::fake();
    $this->postJson($base.'/restores', ['file' => UploadedFile::fake()->createWithContent('x.zip', 'no zip')])->assertUnprocessable()->assertJsonPath('code', 'NOT_A_BACKUP');
    $restore = $this->postJson($base.'/restores', ['file' => new UploadedFile($file, 'b.zip', 'application/zip', null, true)])->assertCreated()
        ->assertJsonPath('data.kind', 'year')->assertJsonPath('data.status', 'checked')->assertJsonPath('data.name', 'ABC Traders (FY 2027-28)')->json('data.id');
    $this->postJson($base.'/imports/'.$restore.'/commit')->assertNotFound();
    $this->postJson($base."/restores/{$restore}/start", ['name' => 'ABC Traders'])->assertUnprocessable()->assertJsonPath('code', 'RESTORE_NAME');
    $plan = $this->user->account->plan;
    $limits = $plan->limits;
    $plan->update(['limits' => ['max_companies' => 1]]);
    $this->postJson($base."/restores/{$restore}/start", ['name' => 'Old year'])->assertUnprocessable()->assertJsonPath('code', 'NOT_AVAILABLE');
    $plan->update(['limits' => $limits]);
    $this->postJson($base."/restores/{$restore}/start", ['name' => 'Old year'])->assertStatus(202)->assertJsonPath('data.status', 'queued');
    $this->postJson($base."/restores/{$restore}/start", ['name' => 'Old year 2'])->assertUnprocessable()->assertJsonPath('code', 'RESTORE_STARTED');
    Queue::assertPushed(RestoreJob::class, 1);
    app()->call([new RestoreJob($restore), 'handle']);
    app()->call([new RestoreJob($restore), 'handle']);
    $company = $this->getJson($base.'/restores/'.$restore)->assertOk()->assertJsonPath('data.status', 'done')->json('data.company_id');
    expect(Company::query()->where('name', 'Old year')->sole()->id)->toBe($company);

    $other = $this->makeUser();
    $theirs = $this->makeCompany($other);
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($other);
    $this->getJson($base.'/restores/'.$restore)->assertNotFound();
    $this->getJson('/api/v1/companies/'.$theirs->id.'/restores/'.$restore)->assertNotFound();
    $this->postJson('/api/v1/companies/'.$theirs->id.'/backup-export', ['financial_year_id' => $year->id])->assertNotFound();
});

it('backs up a year and restores a file from the web pages', function () {
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $year = FinancialYear::query()->where('label', '2026-27')->sole();
    Livewire::test(YearlyBackup::class)->callAction('exportYear', ['financial_year_id' => $year->id])->assertHasNoActionErrors()->assertSee('2026-27');
    $export = Export::query()->sole();
    expect($export->financial_year_id)->toBe($year->id);

    Livewire::test(RestorePage::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('b.zip', (string) Storage::disk('local')->get((string) $export->file_path))])
        ->call('check')->assertSee('Backup of financial year 2026-27')->assertSet('name', 'ABC Traders (FY 2026-27)')
        ->set('name', 'From web')->call('restore')->assertSee('is ready')->assertSee('Open the restored company');
    expect(Company::query()->where('name', 'From web')->sole()->account_id)->toBe($this->user->account_id);
});
