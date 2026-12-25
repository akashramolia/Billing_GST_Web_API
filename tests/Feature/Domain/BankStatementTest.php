<?php

declare(strict_types=1);

use App\Domain\Accounting\VoucherService;
use App\Domain\BankStatements\BankStatementService;
use App\Domain\BankStatements\PasswordBook;
use App\Domain\BankStatements\StatementParser;
use App\Domain\BankStatements\StatementPdf;
use App\Domain\Exceptions\DomainException;
use App\Domain\Reports\ReportRegistry;
use App\Domain\Saas\SubscriberAdmin;
use App\Enums\VoucherType;
use App\Filament\App\Pages\BankBook;
use App\Filament\App\Pages\ImportBankStatement;
use App\Models\AccountGroup;
use App\Models\BankAccountSecret;
use App\Models\BankPasswordPattern;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\MonthLock;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/* Module 25 (T-231, Akash 25 Dec). The sample PDFs are made by tests/fixtures/bank-statements/make.py. */

function samplePdf(string $name): string
{
    return (string) file_get_contents(base_path("tests/fixtures/bank-statements/{$name}.pdf"));
}

/** @return array<string, mixed> */
function readSample(string $name, array $passwords = []): array
{
    $pdf = StatementPdf::open(samplePdf($name), $passwords);
    expect($pdf)->not->toBeNull();

    return (new StatementParser)->parse($pdf);
}

function bankLedger(string $name, array $more = []): Ledger
{
    return Ledger::query()->create(['name' => $name, 'group_id' => AccountGroup::idForKey('bank_accounts')] + $more);
}

function startImport(Ledger $bank, string $sample, ?string $password = null): BankStatement
{
    Storage::disk('local')->put("tmp-uploads/{$sample}.pdf", samplePdf($sample));

    return app(BankStatementService::class)->start($bank->company, $bank, "tmp-uploads/{$sample}.pdf", "{$sample}.pdf", $password);
}

function groupAdmin(): User
{
    $admin = User::query()->create(['name' => 'Group', 'email' => uniqid().'@example.com', 'password' => 'password123']);
    $admin->forceFill(['is_platform_admin' => true, 'admin_role' => User::ROLE_GROUP, 'email_verified_at' => now()])->save();

    return $admin;
}

beforeEach(function () {
    Storage::fake('local');
    $this->owner = $this->makeUser();
    $this->company = $this->makeCompany($this->owner, '24', ['name' => 'Shree Ganesh Traders']);
    $this->admin = groupAdmin();
    $this->owner->account->update(['admin_id' => $this->admin->id]);
    // As in the web panel while impersonating: the subscriber's login with the admin's id in the session.
    $this->impersonate = function (): void {
        $this->actingAs($this->owner);
        session(['impersonator_id' => $this->admin->id]);
        request()->setLaravelSession(session()->driver());
    };
});

it('reads every sample layout and proves each amount with the running balance', function (string $name, ?string $password, int $count, string $opening, string $closing) {
    $r = readSample($name, $password === null ? [] : ['wrong', $password]);
    expect($r['lines'])->toHaveCount($count)->and($r['opening'])->toBe($opening)->and($r['closing'])->toBe($closing)->and($r['unproved'])->toBe(0);
    $sum = Money::of($r['opening']);
    foreach ($r['lines'] as $l) {
        $sum = $sum->plus($l['deposit'])->minus($l['withdrawal']);
        expect((string) $sum)->toBe($l['balance']);
    }
})->with([
    'reference column, two pages, AES-128' => ['ref-column-two-pages', '87654321', 66, '100000.00', '537412.80'],
    'date on two lines, RC4' => ['date-on-two-lines', '55512140285', 4, '25000.00', '99012.00'],
    'serial number and centred text, AES-256' => ['serial-and-centred', 'rame1402', 4, '5000.00', '60750.01'],
    'one amount column with (Dr)/(Cr)' => ['one-amount-column', null, 3, '10000.00', '13465.59'],
    'newest first, overdrawn' => ['newest-first', null, 4, '-2000.00', '2000.00'],
]);

it('reads the text, dates and references of an entry', function () {
    $two = readSample('date-on-two-lines', ['55512140285'])['lines'];
    expect($two[0])->toMatchArray(['date' => '2026-04-01', 'withdrawal' => '1200.00', 'deposit' => '0.00', 'reference' => 'TRANSFER TO 4897'])
        ->and($two[3]['date'])->toBe('2026-04-30');
    $centred = readSample('serial-and-centred', ['rame1402'])['lines'];
    expect($centred[2]['narration'])->toBe('BIL/INFT/EDA1234567/Rent April/KRISHNA ESTATE')
        ->and($centred[0]['narration'])->toStartWith('UPI/609312345678/Oil');
    $newest = readSample('newest-first')['lines'];
    expect(array_column($newest, 'date'))->toBe(['2026-04-10', '2026-04-11', '2026-04-11', '2026-04-12'])
        ->and($newest[1]['narration'])->toEndWith('PO 9');
});

it('says so when the PDF is a scan or needs a password', function () {
    expect(StatementPdf::open(samplePdf('serial-and-centred'), ['nope']))->toBeNull()
        ->and(fn () => readSample('scanned'))->toThrow(DomainException::class, 'scanned picture');
});

it('opens with the owner password too, like other PDF readers', function (string $name) {
    $content = file_get_contents(base_path('tests/fixtures/bank-statements/'.$name.'.pdf'));
    expect(StatementPdf::open($content, ['bank-owner'])?->hasText())->toBeTrue()
        ->and(StatementPdf::open($content, ['bank-owneR']))->toBeNull();
})->with(['date-on-two-lines', 'ref-column-two-pages', 'serial-and-centred']);

it('tells the pattern behind a password', function (string $password, ?string $pattern, array $facts) {
    $known = ['name' => ['Ramesh Bhai Patel'], 'mobile' => ['9876555512'], 'acct' => ['50200012345678'], 'cust' => ['87654321'], 'pan' => ['ABCDE1234F']];
    $told = PasswordBook::explain($password, $known);
    expect($told['pattern'] ?? null)->toBe($pattern);
    if ($pattern !== null) {
        expect($told['facts'])->toMatchArray($facts)->and(PasswordBook::expand($pattern, $told['facts'] === [] ? $known : array_merge($known, array_map(fn ($v) => [$v], $told['facts']))))->toContain($password);
    }
})->with([
    ['87654321', '{cust}', []],
    ['rame1402', '{name:4:lower}{dob:DDMM}', ['dob' => '1402']],
    ['RAME14021985', '{name:4:upper}{dob:DDMMYYYY}', ['dob' => '14021985']],
    ['55512140285', '{mobile:-5}{dob:DDMMYY}', ['dob' => '140285']],
    ['1402@5512', '{dob:DDMM}@{mobile:-4}', ['dob' => '1402']],
    ['abcde1234f', '{pan:lower}', []],
    ['something', null, []],
]);

it('asks for the password once, learns the pattern and opens the next statement alone', function () {
    ($this->impersonate)();
    $bank = bankLedger('ICICI Current', ['ifsc' => 'ICIC0001234']);
    $statement = startImport($bank, 'serial-and-centred');
    expect($statement->status)->toBe(BankStatement::LOCKED);
    $path = $statement->file_path;
    Storage::disk('local')->assertExists($path);

    $service = app(BankStatementService::class);
    expect(fn () => $service->unlock($this->company, $statement, 'wrong'))->toThrow(DomainException::class, 'did not open');
    $service->unlock($this->company, $statement, 'rame1402');
    expect($statement->refresh()->status)->toBe(BankStatement::REVIEW)->and($statement->lines)->toHaveCount(4)->and($statement->file_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);

    $pattern = BankPasswordPattern::query()->where('bank', 'ICIC')->where('pattern', '{name:4:lower}{dob:DDMM}')->sole();
    expect($pattern->uses)->toBe(1);
    // The password is not readable in the database, nor part of any output of the models.
    expect((string) DB::table('bank_account_secrets')->value('facts'))->not->toContain('rame')
        ->and(json_encode(BankAccountSecret::query()->first()))->not->toContain('facts')
        ->and(json_encode($pattern))->not->toContain('dob');

    // A second account of the same person at another bank opens with what was learnt, without asking.
    BankAccountSecret::query()->first()->forceFill(['facts' => array_diff_key(BankAccountSecret::query()->first()->facts, ['password' => 1])])->save();
    expect(startImport(bankLedger('Axis Savings', ['bank_name' => 'Axis Bank']), 'serial-and-centred')->status)->toBe(BankStatement::REVIEW);
});

it('opens with a known bank pattern and the numbers saved in the company', function () {
    ($this->impersonate)();
    $this->company->update(['mobile' => '9876555512']);
    BankAccountSecret::query()->create(['ledger_id' => bankLedger('Other')->id, 'facts' => ['dob' => ['140285']]]);
    expect(startImport(bankLedger('SBI Current', ['ifsc' => 'SBIN0001234']), 'date-on-two-lines')->status)->toBe(BankStatement::REVIEW);
});

it('saves entries as receipts and payments, finds ledgers, and keeps the books balanced', function () {
    ($this->impersonate)();
    $bank = bankLedger('SBI Current', ['opening_balance' => '25000', 'opening_type' => 'dr']);
    $mehta = $this->party('Mehta Textiles');
    $kiran = $this->party('Kiran Packaging', 'supplier');
    $statement = startImport($bank, 'date-on-two-lines', '55512140285');
    $lines = $statement->lines()->get();
    $cash = Ledger::query()->where('system_key', 'cash')->value('id');
    expect($lines->pluck('counter_ledger_id')->all())->toBe([null, $mehta->id, $cash, null]);

    $service = app(BankStatementService::class);
    $service->change($lines[0], ['counter_ledger_id' => $kiran->id]);
    $result = $service->import($this->company, $statement, $this->owner);
    expect($result)->toBe(['imported' => 4, 'failed' => 0, 'suspense' => 1])->and($statement->refresh()->status)->toBe(BankStatement::DONE);

    $v = Voucher::query()->with('entries')->orderBy('date')->orderBy('id')->get();
    expect($v->pluck('voucher_type.value')->all())->toBe(['payment', 'receipt', 'receipt', 'receipt'])
        ->and($v[0]->payment_mode->value)->toBe('upi')->and($v[0]->entries->pluck('debit', 'ledger_id')->all()[$kiran->id])->toBe('1200.00');
    [$rows, $meta] = ReportRegistry::make('bank-book')->run(['ledger_id' => $bank->id, 'from' => '2026-04-01', 'to' => '2026-04-30']);
    expect($meta['totals'])->toMatchArray(['opening' => '25000.00', 'debit' => '75212.00', 'credit' => '1200.00', 'closing' => '99012.00'])
        ->and($rows)->toHaveCount(5)->and($rows[1]['reference'])->toBe('TRANSFER TO 4897');
    [, $tb] = ReportRegistry::make('trial-balance')->run(['from' => '2026-04-01', 'to' => '2026-04-30']);
    expect(DB::table('ledger_entries')->sum('debit'))->toBe(DB::table('ledger_entries')->sum('credit'))->and($tb)->toBeArray();

    // Pressing again, or reading the same statement again, saves nothing twice.
    $service->import($this->company, $statement, $this->owner);
    $again = startImport($bank, 'date-on-two-lines');
    expect($again->lines()->where('status', 'duplicate')->count())->toBe(4)
        ->and($service->import($this->company, $again, $this->owner)['imported'])->toBe(0)->and(Voucher::query()->count())->toBe(4);

    // After its voucher is deleted the entry can come in again, with the ledger used last time.
    app(VoucherService::class)->delete($v[0], $this->owner);
    $line = startImport($bank, 'date-on-two-lines')->lines()->first();
    expect($line->status)->toBe('new')->and(startImport($bank, 'date-on-two-lines')->lines()->get()[1]->status)->toBe('duplicate');
});

it('uses the ledger an entry was moved to in the voucher', function () {
    ($this->impersonate)();
    $bank = bankLedger('Axis');
    $service = app(BankStatementService::class);
    $statement = startImport($bank, 'one-amount-column');
    $service->import($this->company, $statement, $this->owner);
    $voucher = $statement->lines()->with('voucher.items')->get()[1]->voucher;
    expect(Ledger::query()->find($voucher->items->first()->ledger_id)->name)->toBe('Suspense A/c');
    $shop = $this->party('Household', 'supplier');
    $voucher->items()->update(['ledger_id' => $shop->id]);
    expect(startImport(bankLedger('Axis 2'), 'one-amount-column')->lines()->get()[1]->counter_ledger_id)->toBe($shop->id);
});

it('leaves out entries that were already entered by hand', function () {
    ($this->impersonate)();
    $bank = bankLedger('Axis');
    $kiran = $this->party('Kiran Packaging', 'supplier');
    $data = ['cash_bank_ledger_id' => $bank->id, 'payment_mode' => 'bank', 'items' => [['ledger_id' => $kiran->id, 'amount' => '6000']]];
    $hand = $this->voucher(VoucherType::Payment, ['date' => '2026-04-09'] + $data);
    $lines = startImport($bank, 'newest-first')->lines()->get();
    expect($lines->pluck('status')->all())->toBe(['new', 'matched', 'new', 'new'])->and($lines[1]->voucher_id)->toBe($hand->id)->and($lines[1]->selected)->toBeFalse();
});

it('keeps the reason of an entry in a locked month and saves it later', function () {
    ($this->impersonate)();
    $statement = startImport(bankLedger('Axis'), 'newest-first');
    $lock = MonthLock::query()->create(['month' => '2026-04']);
    $service = app(BankStatementService::class);
    expect($service->import($this->company, $statement, $this->owner))->toMatchArray(['imported' => 0, 'failed' => 4])
        ->and($statement->lines()->first()->error)->toContain('locked')->and($statement->refresh()->status)->toBe('review');
    $lock->delete();
    app()->forgetInstance(BankStatementService::class);
    $this->app->forgetScopedInstances();
    app(CurrentCompany::class)->set($this->company);
    expect(app(BankStatementService::class)->import($this->company, $statement, $this->owner)['imported'])->toBe(4);
});

it('warns when the statement belongs to another account', function () {
    ($this->impersonate)();
    expect(startImport(bankLedger('A', ['bank_account_no' => '912020009999999']), 'newest-first')->account_mismatch)->toBeTrue()
        ->and(startImport(bankLedger('B', ['bank_account_no' => '912020001234567']), 'newest-first')->account_mismatch)->toBeFalse();
});

it('shows the Bank Book to the owner without the import, and the import to a group admin', function () {
    Filament::setCurrentPanel('app');
    $this->actingAs($this->owner);
    $book = '/app/'.$this->company->slug.'/bank-book';
    $this->get($book)->assertOk()->assertSee('Bank Book')->assertDontSee('Import bank statement');
    $this->get($book.'/import')->assertForbidden();
    expect(fn () => startImport(bankLedger('X'), 'newest-first'))->toThrow(DomainException::class, 'Only an admin');
    $this->withSession(['impersonator_id' => $this->admin->id]);
    $this->get($book)->assertOk()->assertSee('Import bank statement');
    $this->get($book.'/import')->assertOk()->assertSee('Statement PDF');
});

it('imports on the web page and never shows a password or pattern', function () {
    // Livewire's test requests carry no session, so the login itself is the admin here.
    $this->owner->forceFill(['is_platform_admin' => true, 'admin_role' => User::ROLE_GROUP])->save();
    $this->actingAs($this->owner);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $bank = bankLedger('ICICI Current', ['ifsc' => 'ICIC0001234']);
    $page = Livewire::test(ImportBankStatement::class)->assertSet('data.ledger_id', $bank->id)
        ->fillForm(['ledger_id' => $bank->id, 'file' => UploadedFile::fake()->createWithContent('april.pdf', samplePdf('serial-and-centred'))])
        ->call('check')->assertSee('This PDF needs its password')
        ->set('password', 'bad')->call('openWithPassword')->assertSee('did not open the PDF')->assertSet('password', '')
        ->set('password', 'rame1402')->call('openWithPassword')->assertSee('KRISHNA ESTATE')->assertDontSee('rame1402')->assertDontSee('{name');
    $line = BankStatementLine::query()->where('line_no', 3)->sole();
    $rent = $this->party('Krishna Estate Rent', 'supplier');
    $page->call('setLedger', $line->id, 'No such ledger')->call('setLedger', $line->id, $rent->name)->assertHasNoErrors();
    expect($line->refresh()->counter_ledger_id)->toBe($rent->id);
    $page->set('picked', [(string) $line->id])->call('choosePicked', false)->assertSee('t be saved', false)->call('importNow')->assertSee('Saved');
    expect(Voucher::query()->count())->toBe(3)->and($line->refresh()->status)->toBe('new');
    Livewire::test(BankBook::class)->assertSee('Withdrawal')->assertSee('NILKANT', false);
});

it('searches the entries and gives one ledger to all selected ones, before and after saving', function () {
    $this->owner->forceFill(['is_platform_admin' => true, 'admin_role' => User::ROLE_GROUP])->save();
    $this->actingAs($this->owner);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $bank = bankLedger('HDFC Current', ['ifsc' => 'HDFC0001234']);
    $service = app(BankStatementService::class);
    Storage::disk('local')->put('s.pdf', samplePdf('ref-column-two-pages'));
    $statement = $service->start($this->company, $bank, 's.pdf', 's.pdf', '87654321');
    $upi = $statement->lines()->where('narration', 'like', '%UPI%')->pluck('id');
    $travel = $this->party('Travel Desk', 'supplier');
    $rent = $this->party('Rent Desk', 'supplier');

    $page = Livewire::test(ImportBankStatement::class)->call('open', $statement->id)
        ->set('picked', ['1'])->set('search', 'upi')->assertSet('picked', [])
        ->assertSee($upi->count().' of 66 entries')->assertDontSee('CHQ PAID')
        ->set('picked', $upi->map(strval(...))->all())
        ->call('assignHead')->assertNotified('Choose the ledger first.')
        ->set('head', 'Travel Desk')->call('assignHead')->assertNotified($upi->count().' entries moved to Travel Desk.')->assertSet('picked', []);
    expect($statement->lines()->where('counter_ledger_id', $travel->id)->pluck('id')->all())->toBe($upi->all());
    $page->set('search', 'no such words')->assertSee('Nothing matches your search.');

    // An entry that will not be saved is left out; saved ones are moved in their voucher.
    $out = $upi->first();
    $service->choose($statement, [$out], false);
    $service->import($this->company, $statement, $this->owner);
    $r = $service->assign($this->company, $statement, $upi->all(), $rent->id, $this->owner);
    expect($r)->toBe(['changed' => $upi->count() - 1, 'skipped' => 1, 'failed' => 0]);
    $line = BankStatementLine::query()->findOrFail($upi->last());
    $number = $line->voucher->voucher_number;
    $entries = LedgerEntry::query()->where('voucher_id', $line->voucher_id)->get();
    expect($entries->pluck('ledger_id')->sort()->values()->all())->toBe(collect([$bank->id, $rent->id])->sort()->values()->all())
        ->and((string) $entries->sum('debit'))->toBe((string) $entries->sum('credit'))
        ->and($line->voucher->refresh()->voucher_number)->toBe($number)
        ->and($line->voucher->reference_no)->toBe($line->reference)
        ->and(LedgerEntry::query()->where('ledger_id', $travel->id)->exists())->toBeFalse();

    // A locked month keeps its entries and says why.
    MonthLock::query()->create(['month' => '2026-04']);
    expect($service->assign($this->company, $statement, [$line->id], $travel->id, $this->owner))->toBe(['changed' => 0, 'skipped' => 0, 'failed' => 1])
        ->and($line->refresh()->counter_ledger_id)->toBe($rent->id)->and($line->error)->not->toBeNull();
});

it('works for the app, for admins only and within the company', function () {
    $bank = bankLedger('ICICI Current', ['ifsc' => 'ICIC0001234']);
    $url = "/api/v1/companies/{$this->company->id}/bank-statements";
    $own = $this->owner->createToken('phone')->plainTextToken;
    $this->withToken($own)->getJson($url)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    $this->withToken($own)->getJson('/api/v1/auth/me')->assertJsonPath('data.can_import_bank_statements', false);

    $token = app(SubscriberAdmin::class)->issueImpersonationToken($this->admin, $this->owner->account)['token'];
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/auth/me')->assertJsonPath('data.can_import_bank_statements', true);
    $file = fn () => UploadedFile::fake()->createWithContent('april.pdf', samplePdf('serial-and-centred'));
    $id = $this->postJson($url, ['ledger_id' => $bank->id, 'file' => $file()])->assertCreated()->assertJsonPath('data.needs_password', true)->json('data.id');
    $this->postJson("{$url}/{$id}/password", ['password' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'PDF_PASSWORD_WRONG');
    $r = $this->postJson("{$url}/{$id}/password", ['password' => 'rame1402'])->assertOk()->assertJsonPath('meta.totals.deposit', '88500.00');
    expect($r->getContent())->not->toContain('rame1402')->not->toContain('file_path');
    $line = $r->json('data.lines.0.id');
    $this->putJson("{$url}/{$id}/lines/{$line}", ['selected' => false])->assertOk()->assertJsonPath('meta.totals.ready', 3);
    $ledger = $this->party('Desk', 'supplier');
    $ids = $r->json('data.lines.*.id');
    $this->putJson("{$url}/{$id}/lines", ['line_ids' => $ids])->assertUnprocessable();
    $this->putJson("{$url}/{$id}/lines", ['line_ids' => $ids, 'counter_ledger_id' => $bank->id])->assertUnprocessable();
    $this->putJson("{$url}/{$id}/lines", ['line_ids' => $ids, 'counter_ledger_id' => $ledger->id])->assertOk()
        ->assertJsonPath('meta.result', ['changed' => 3, 'skipped' => 1, 'failed' => 0])->assertJsonPath('data.lines.1.counter_ledger_name', 'Desk');
    $this->postJson("{$url}/{$id}/commit")->assertOk()->assertJsonPath('meta.result.imported', 3)->assertJsonPath('data.lines.1.status', 'imported');
    $this->deleteJson("{$url}/{$id}")->assertUnprocessable();
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.saved_count', 3)->assertJsonPath('meta.accounts.0.name', 'ICICI Current');

    // Another subscriber's admin or company never reaches it.
    $other = $this->makeUser();
    $otherCompany = $this->makeCompany($other);
    $other->account->update(['admin_id' => $this->admin->id]);
    $token = app(SubscriberAdmin::class)->issueImpersonationToken($this->admin, $other->account->refresh())['token'];
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson("{$url}/{$id}")->assertNotFound();
    $this->getJson("/api/v1/companies/{$otherCompany->id}/bank-statements/{$id}")->assertNotFound();
    $this->putJson("/api/v1/companies/{$otherCompany->id}/bank-statements/{$id}/lines", ['line_ids' => $ids, 'selected' => false])->assertNotFound();
    $this->postJson("/api/v1/companies/{$otherCompany->id}/bank-statements", ['ledger_id' => $bank->id, 'file' => $file()])->assertNotFound();
});
