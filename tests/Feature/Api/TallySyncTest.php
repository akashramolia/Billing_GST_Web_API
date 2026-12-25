<?php

declare(strict_types=1);

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\MonthLockService;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Domain\Saas\SubscriberAdmin;
use App\Domain\TallySync\Connections;
use App\Domain\TallySync\VoucherReader;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Filament\App\Pages\TallySync;
use App\Filament\App\Resources\SalesInvoices\Pages\EditSalesInvoice;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\MonthLock;
use App\Models\Product;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\TallyTask;
use App\Models\User;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeTally;

/** One subscriber with sync turned on, a simulated Tally and a connector that runs until there is nothing left to do. */
beforeEach(function () {
    CarbonImmutable::setTestNow('2026-06-20 10:00');
    $this->travelTo('2026-06-20 10:00');
    $this->user = $this->makeUser();
    $this->user->account->update(['tally_sync' => true]);
    $this->company = $this->makeCompany($this->user);
    $this->tally = new FakeTally;
});

function tallyPost(string $path, array $json, string $token)
{
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/tally-connector/'.$path, $json);
}

function pairTally(Company $company): string
{
    $code = app(Connections::class)->newCode($company, test()->user);

    return test()->postJson('/api/v1/tally-connector/pair', ['code' => strtolower($code), 'device' => 'OFFICE-PC', 'version' => '1.0.0'])->assertOk()->json('data.token');
}

/** Polls like the connector does, until Aristo has no more work. */
function runTally(string $token, ?FakeTally $tally = null): array
{
    $tally ??= test()->tally;
    for ($i = 0; $i < 200; $i++) {
        $answer = tallyPost('poll', ['version' => '1.0.0', 'tally' => true, 'companies' => [['name' => 'Demo Tally Co', 'guid' => FakeTally::GUID]]], $token)->assertOk()->json('data');
        foreach ($answer['tasks'] as $t) {
            if ($t['op'] === 'export') {
                test()->call('POST', "/api/v1/tally-connector/tasks/{$t['id']}/result", [], [], [], [
                    'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/gzip', 'HTTP_ACCEPT' => 'application/json',
                ], gzencode($tally->export($t)))->assertOk();
            } else {
                tallyPost("tasks/{$t['id']}/result", ['parts' => $tally->import($t['parts'])], $token)->assertOk();
            }
        }
        if ($answer['tasks'] === [] && $answer['wait'] > 5) {
            app(CurrentCompany::class)->set(test()->company);

            return $answer;
        }
    }
    throw new RuntimeException('The sync never settled: '.json_encode($answer).json_encode(TallyLink::query()->withoutGlobalScopes()->whereIn('state', ['incoming', 'outgoing', 'sent'])->get(['kind', 'name', 'state', 'reason', 'message'])));
}

function startTally(array $options = []): string
{
    $token = pairTally(test()->company);
    runTally($token);
    $c = app(Connections::class);
    $c->choose($c->for(test()->company), FakeTally::GUID, '2026-04-01');
    runTally($token);
    expect($c->for(test()->company)->status)->toBe('review');
    $c->start($c->for(test()->company), ...$options);
    runTally($token);

    return $token;
}

function syncAgain(string $token): void
{
    $c = app(Connections::class);
    $c->syncNow($c->for(test()->company));
    runTally($token);
}

function saleInTally(FakeTally $t, string $no = 'SS/1', string $date = '20260405', ?int $id = null, string $qty = '10'): int
{
    $amount = Money::str(Money::of($qty)->multipliedBy(100));
    $tax = Money::str(Money::of($amount)->multipliedBy('0.09'));
    $total = Money::str(Money::of($amount)->plus($tax)->plus($tax));

    return $t->voucher('Sales', $no, $date, ['Balaji Wafers' => "-{$total}", 'Sales @ 18%' => $amount, 'CGST' => $tax, 'SGST' => $tax], 'Balaji Wafers',
        ['Chair' => ["{$qty} Nos", '100.00', $amount, 'Sales @ 18%', '18']], id: $id, bills: ['Balaji Wafers' => [['New Ref', $no, "-{$total}"]]]);
}

function attention(): array
{
    return TallyLink::query()->where('state', 'attention')->pluck('reason', 'message')->all();
}

function balanceOf(string $ledger): string
{
    return (string) app(LedgerBalances::class)->balance(Ledger::query()->where('name', $ledger)->firstOrFail());
}

test('nothing is written before the user presses start', function () {
    saleInTally($this->tally);
    $token = pairTally($this->company);
    runTally($token);
    $c = app(Connections::class);
    $c->choose($c->for($this->company), FakeTally::GUID, '2026-04-01');
    runTally($token);

    expect(Voucher::query()->count())->toBe(0)->and(Ledger::query()->where('name', 'Balaji Wafers')->exists())->toBeFalse()
        ->and(TallyLink::query()->where('kind', 'voucher')->count())->toBe(1);
});

test('tally entries of every kind come in with the same amounts', function () {
    $t = $this->tally;
    saleInTally($t);
    // Two rates, two sales ledgers, freight without GST, TDS taken off, and Tally's own round off.
    $t->ledger('Freight', 'Indirect Incomes');
    $t->ledger('TDS Receivable', 'Loans & Advances (Asset)');
    $t->voucher('Sales', 'SS/2', '20260406', [
        'Balaji Wafers' => '-1712.00', 'Sales @ 18%' => '333.33', 'Sales @ 5%' => '1200.55', 'CGST' => '60.02', 'SGST' => '60.01', 'Freight' => '100.00', 'TDS Receivable' => '-42.00', 'Rounded Off' => '0.09',
    ], 'Balaji Wafers', ['Chair' => ['3 Nos', '111.11', '333.33', 'Sales @ 18%', '18'], 'Rice' => ['5 Nos', '240.11', '1200.55', 'Sales @ 5%', '5']]);
    // An invoice without items, for a service, to another state.
    $t->ledger('Consulting @ 18%', 'Direct Incomes');
    $t->voucher('Sales', 'SS/3', '20260407', ['Balaji Wafers' => '-590.00', 'Consulting @ 18%' => '500.00', 'IGST' => '90.00'], 'Balaji Wafers');
    $t->voucher('Purchase', '7', '20260408', ['Shree Traders' => '1180.00', 'Purchase A/c' => '-1000.00', 'CGST' => '-90.00', 'SGST' => '-90.00'], 'Shree Traders',
        ['Chair' => ['20 Nos', '50.00', '-1000.00', 'Purchase A/c', '18']], '<REFERENCE>ST-99</REFERENCE>');
    $t->voucher('Receipt', '1', '20260409', ['Balaji Wafers' => '500.00', 'HDFC Bank' => '-500.00'], 'Balaji Wafers', bills: ['Balaji Wafers' => [['Agst Ref', 'SS/1', '500.00']]]);
    $t->voucher('Payment', '1', '20260410', ['Shree Traders' => '-300.00', 'Cash' => '300.00'], 'Shree Traders');
    $t->voucher('Contra', '1', '20260411', ['HDFC Bank' => '-200.00', 'Cash' => '200.00']);
    $t->voucher('Journal', '1', '20260412', ['Freight' => '-10.00', 'Shree Traders' => '10.00']);
    $t->voucher('Credit Note', '1', '20260413', ['Balaji Wafers' => '118.00', 'Sales @ 18%' => '-100.00', 'CGST' => '-9.00', 'SGST' => '-9.00'], 'Balaji Wafers', ['Chair' => ['1 Nos', '100.00', '-100.00', 'Sales @ 18%', '18']]);
    $t->voucher('Debit Note', '1', '20260414', ['Shree Traders' => '-59.00', 'Purchase A/c' => '50.00', 'CGST' => '4.50', 'SGST' => '4.50'], 'Shree Traders');
    // A receipt with bank charges does not fit our receipt.
    $t->voucher('Receipt', '2', '20260415', ['Balaji Wafers' => '100.00', 'Freight' => '-2.00', 'HDFC Bank' => '-98.00'], 'Balaji Wafers');
    $t->voucher('Stock Journal', '1', '20260415', []);
    startTally();

    expect(attention())->toBe([]);
    $of = fn (string $type) => Voucher::query()->where('voucher_type', $type)->orderBy('id')->get();
    expect($of('sales')->pluck('grand_total', 'voucher_number')->all())->toBe(['SS/1' => '1180.00', 'SS/2' => '1712.00', 'SS/3' => '590.00'])
        ->and($of('sales')[1]->only(['taxable_total', 'cgst_total', 'sgst_total', 'round_off']))->toBe(['taxable_total' => '1533.88', 'cgst_total' => '60.02', 'sgst_total' => '60.01', 'round_off' => '0.09'])
        ->and($of('sales')[2]->is_interstate)->toBeTrue()->and($of('sales')[2]->igst_total)->toBe('90.00')
        ->and($of('purchase')[0]->reference_no)->toBe('ST-99')
        ->and($of('receipt')->pluck('voucher_number')->all())->toBe(['1'])
        ->and($of('journal')->pluck('voucher_number')->all())->toBe(['Contra/1', '1', 'Receipt/2'])
        ->and($of('credit_note')[0]->note_type)->toBe('item')->and($of('debit_note')[0]->note_type)->toBe('financial');

    // Every ledger ends where Tally has it (debit positive here). Aristo keeps input and output GST apart.
    $want = ['Cash' => '4500.00', 'HDFC Bank' => '798.00', 'Sales @ 18%' => '-1233.33', 'Sales @ 5%' => '-1200.55', 'Freight' => '-88.00', 'TDS Receivable' => '42.00',
        'Consulting @ 18%' => '-500.00', 'Purchase A/c' => '950.00', 'Balaji Wafers' => '3764.00', 'Shree Traders' => '-831.00', 'Round Off' => '-0.09'];
    expect(array_map('balanceOf', array_combine(array_keys($want), array_keys($want))))->toBe($want);
    expect((string) Money::of(balanceOf('Output CGST'))->plus(balanceOf('Input CGST')))->toBe('-55.52');
    expect((string) LedgerEntry::query()->sum('debit'))->toBe((string) LedgerEntry::query()->sum('credit'));
    // Stock moved although the company does not allow negative stock, and that setting is untouched.
    expect((string) app(FifoStockService::class)->qtyOnHand(Product::query()->where('name', 'Chair')->first()))->toBe('8.000')
        ->and((bool) $this->company->fresh()->setting('allow_negative_stock'))->toBeFalse();
    // The receipt is set against its bill.
    expect(BillReference::query()->where('ref_type', 'against')->value('bill_no'))->toBe('SS/1');
});

test('a machine bought with other costs on one entry is an item with its gst, like the costs', function () {
    $t = $this->tally;
    $t->master('group', 'Plant & Machinery', '<PARENT>Fixed Assets</PARENT>');
    $t->ledger('Lathe LX200', 'Fixed Assets');
    $t->ledger('Voltage Stabilizer', 'Plant & Machinery');
    $t->ledger('Transit Insurance', 'Indirect Expenses');
    $buy = function (string $no, array $costs, string $tax, array $items = []) use ($t): void {
        $total = Money::sum([...array_map(fn ($a) => ltrim($a, '-'), $costs), $tax, $tax]);
        $t->voucher('Purchase', $no, '20260408', ['Shree Traders' => Money::str($total), ...$costs, 'CGST' => "-{$tax}", 'SGST' => "-{$tax}"], 'Shree Traders', $items);
    };
    // GST on all three; on the machine only; two machines at two rates, which no single rate explains; no GST; and next to a stock item.
    $buy('1', ['Lathe LX200' => '-200000.00', 'Voltage Stabilizer' => '-50000.00', 'Transit Insurance' => '-1000.00'], '22590.00');
    $buy('2', ['Lathe LX200' => '-200000.00', 'Transit Insurance' => '-1000.00'], '18000.00');
    $buy('3', ['Lathe LX200' => '-100000.00', 'Voltage Stabilizer' => '-10000.00'], '9250.00');
    $buy('4', ['Lathe LX200' => '-5000.00', 'Transit Insurance' => '-100.00'], '0.00');
    $buy('5', ['Purchase A/c' => '-1000.00', 'Voltage Stabilizer' => '-50000.00'], '4590.00', ['Chair' => ['20 Nos', '50.00', '-1000.00', 'Purchase A/c', '18']]);
    startTally();

    // Only the one that no single rate explains is shown to the user.
    expect(TallyLink::query()->where('state', 'attention')->pluck('reason', 'name')->all())->toBe(['3' => 'check']);
    $lines = Voucher::query()->with('items.product')->orderBy('id')->get()->mapWithKeys(fn (Voucher $v) => [
        $v->voucher_number => $v->items->map(fn ($i) => ($i->product->name ?? 'charge')." {$i->taxable_amount} @ {$i->gst_rate}")->all(),
    ])->all();
    expect($lines)->toBe([
        '1' => ['Lathe LX200 200000.00 @ 18.00', 'Voltage Stabilizer 50000.00 @ 18.00', 'Transit Insurance 1000.00 @ 18.00'],
        '2' => ['Lathe LX200 200000.00 @ 18.00', 'Transit Insurance 1000.00 @ 0.00'],
        '3' => ['Lathe LX200 100000.00 @ 0.00', 'Voltage Stabilizer 10000.00 @ 0.00'],
        '4' => ['Lathe LX200 5000.00 @ 0.00', 'Transit Insurance 100.00 @ 0.00'],
        '5' => ['Chair 1000.00 @ 18.00', 'Voltage Stabilizer 50000.00 @ 18.00'],
    ]);
    expect(Voucher::query()->where('voucher_number', '1')->first()->only(['taxable_total', 'cgst_total', 'sgst_total', 'grand_total']))
        ->toBe(['taxable_total' => '251000.00', 'cgst_total' => '22590.00', 'sgst_total' => '22590.00', 'grand_total' => '296180.00']);
    expect(array_map('balanceOf', ['Lathe LX200', 'Voltage Stabilizer', 'Transit Insurance']))->toBe(['505000.00', '110000.00', '2100.00']);
});

test('a bill from tally that does not add up here is saved and shown to the user until they say it is right', function () {
    $t = $this->tally;
    $t->ledger('Lathe LX200', 'Fixed Assets');
    $t->ledger('Deposit', 'Loans & Advances (Asset)');
    $t->ledger('Transit Insurance', 'Indirect Expenses');
    $id = $t->voucher('Purchase', '1', '20260408', ['Shree Traders' => '119250.00', 'Lathe LX200' => '-100000.00', 'Transit Insurance' => '-10000.00', 'CGST' => '-4625.00', 'SGST' => '-4625.00'], 'Shree Traders');
    // No GST at all, and nearly everything in a ledger that is no item.
    $t->voucher('Purchase', '2', '20260409', ['Shree Traders' => '5100.00', 'Deposit' => '-5000.00', 'Transit Insurance' => '-100.00'], 'Shree Traders');
    saleInTally($t);
    $token = startTally();

    $open = fn () => TallyLink::query()->where('state', 'attention')->orderBy('id')->get();
    expect($open()->pluck('reason', 'name')->all())->toBe(['1' => 'check', '2' => 'check'])
        ->and($open()[0]->message)->toContain('₹ 9,250.00')->and($open()[1]->message)->toContain('₹ 5,000.00')
        ->and(Voucher::query()->count())->toBe(3)->and(Voucher::query()->where('voucher_number', '1')->value('grand_total'))->toBe('119250.00');

    $c = app(Connections::class);
    expect(Connections::actions($open()[0]))->toBe(['right' => 'I checked it, it is right']);
    $c->act($c->for($this->company), $open()[0], 'right');
    syncAgain($token);
    expect($open()->pluck('name')->all())->toBe(['2']);

    // Changed in Tally afterwards: looked at again.
    $t->voucher('Purchase', '1', '20260408', ['Shree Traders' => '119350.00', 'Lathe LX200' => '-100000.00', 'Transit Insurance' => '-10100.00', 'CGST' => '-4625.00', 'SGST' => '-4625.00'], 'Shree Traders', id: $id);
    syncAgain($token);
    expect($open()->pluck('name')->sort()->values()->all())->toBe(['1', '2']);
    $this->actingAs($this->user);
    Filament\Facades\Filament::setCurrentPanel('app');
    Filament\Facades\Filament::setTenant($this->company);
    Livewire\Livewire::test(TallySync::class)->assertSee('Please check this bill')->callTableAction('entry_right', $open()[0])->callTableAction('entry_right', $open()[0]);
    expect($open())->toHaveCount(0)->and(TallyLink::query()->where('kind', 'voucher')->pluck('state')->unique()->all())->toBe(['synced']);
});

test('a change, a cancel and a delete in tally follow, and nothing is deleted by itself', function () {
    $a = saleInTally($this->tally);
    $b = saleInTally($this->tally, 'SS/2');
    $c = saleInTally($this->tally, 'SS/3');
    $token = startTally();
    expect(Voucher::query()->count())->toBe(3);

    saleInTally($this->tally, 'SS/1-A', id: $a, qty: '12');
    $this->tally->vouchers[$b]['xml'] .= '<ISCANCELLED>Yes</ISCANCELLED>';
    $this->tally->vouchers[$b]['alter'] = 9000;
    unset($this->tally->vouchers[$c]);
    syncAgain($token);

    $rows = Voucher::query()->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows[0]->only(['voucher_number', 'grand_total']))->toBe(['voucher_number' => 'SS/1-A', 'grand_total' => '1416.00'])
        ->and($rows[1]->isCancelled())->toBeTrue()->and($rows[2]->isCancelled())->toBeFalse()
        ->and(array_values(attention()))->toBe(['deleted_there']);

    $link = TallyLink::query()->where('state', 'attention')->first();
    app(Connections::class)->act($link->connection, $link, 'delete');
    expect(Voucher::query()->count())->toBe(2);
});

test('an entry made in tally cannot be changed here while the sync is on', function () {
    saleInTally($this->tally);
    startTally();
    $v = Voucher::query()->first();
    Sanctum::actingAs($this->user);
    $this->deleteJson("/api/v1/companies/{$this->company->id}/sales-invoices/{$v->id}")->assertStatus(422)->assertJsonPath('code', 'MANAGED_IN_TALLY');
    $this->postJson("/api/v1/companies/{$this->company->id}/sales-invoices/{$v->id}/cancel", ['reason' => 'x'])->assertStatus(422)->assertJsonPath('code', 'MANAGED_IN_TALLY');

    app(Connections::class)->disconnect(TallyConnection::query()->first());
    $this->postJson("/api/v1/companies/{$this->company->id}/sales-invoices/{$v->id}/cancel", ['reason' => 'x'])->assertOk();
});

/** @param array<string, mixed> $more */
function saleHere(array $more = []): Voucher
{
    $party = Ledger::query()->where('name', 'New Client')->first() ?? test()->party('New Client');
    $product = Product::query()->where('name', 'Table')->first() ?? test()->product('Table', '18', '100', '10');

    return test()->voucher(VoucherType::Sales, $more + ['date' => '2026-05-02', 'party_ledger_id' => $party->id, 'items' => [['product_id' => $product->id, 'qty' => '2', 'rate' => '250']]], test()->user);
}

test('bills made here go to tally with what they need, and later edits and cancels follow', function () {
    $before = saleHere();
    $token = startTally();

    $sent = fn () => array_values(array_filter($this->tally->vouchers, fn ($v) => $v['remote'] !== null));
    expect(attention())->toBe([])->and($sent())->toHaveCount(1)
        ->and($sent()[0]['remote'])->toBe("aristo-{$this->company->id}-sales-{$before->id}")
        ->and($sent()[0]['xml'])->toContain('<VOUCHERNUMBER>'.$before->voucher_number.'</VOUCHERNUMBER>')->toContain('<AMOUNT>-590.00</AMOUNT>')
        ->and($this->tally->masters['ledger'])->toHaveKey('New Client')->and($this->tally->masters['item'])->toHaveKey('Table')
        ->and($this->tally->masters['vchtype']['Aristo Sales']['xml'])->toContain('Manual');
    $link = TallyLink::query()->where('record_id', $before->id)->where('kind', 'voucher')->first();
    expect($link->only(['state', 'origin']))->toBe(['state' => 'synced', 'origin' => 'aristo'])->and($link->tally_guid)->not->toBeNull();

    // All other kinds, made while the sync runs.
    $client = $before->party_ledger_id;
    $supplier = $this->party('Vendor', 'supplier')->id;
    $cash = Ledger::query()->where('system_key', 'cash')->value('id');
    $table = $before->items->first()->product_id;
    $this->voucher(VoucherType::Purchase, ['date' => '2026-05-03', 'party_ledger_id' => $supplier, 'reference_no' => 'V-1', 'items' => [['product_id' => $table, 'qty' => '5', 'rate' => '10']]]);
    $bill = BillReference::query()->where('voucher_id', $before->id)->value('id');
    $this->voucher(VoucherType::Receipt, ['date' => '2026-05-04', 'cash_bank_ledger_id' => $cash, 'payment_mode' => 'cash', 'items' => [['ledger_id' => $client, 'amount' => '100', 'allocations' => [['type' => 'against', 'bill_reference_id' => $bill, 'amount' => '100']]]]]);
    $this->voucher(VoucherType::Payment, ['date' => '2026-05-04', 'cash_bank_ledger_id' => $cash, 'payment_mode' => 'cash', 'items' => [['ledger_id' => $supplier, 'amount' => '20']]]);
    $this->voucher(VoucherType::Journal, ['date' => '2026-05-05', 'items' => [['ledger_id' => $client, 'dr_cr' => 'dr', 'amount' => '5'], ['ledger_id' => $supplier, 'dr_cr' => 'cr', 'amount' => '5']]]);
    $this->voucher(VoucherType::CreditNote, ['date' => '2026-05-06', 'party_ledger_id' => $client, 'original_voucher_id' => $before->id, 'reason' => 'Return', 'items' => [['product_id' => $table, 'qty' => '1', 'rate' => '250']]]);
    $this->voucher(VoucherType::DebitNote, ['date' => '2026-05-06', 'party_ledger_id' => $supplier, 'reason' => 'Return', 'items' => [['product_id' => $table, 'qty' => '1', 'rate' => '10']]]);
    runTally($token);
    expect(attention())->toBe([])->and($sent())->toHaveCount(7)
        ->and(implode('', array_column($sent(), 'xml')))->toContain('<BILLTYPE>Agst Ref</BILLTYPE>')->toContain('<REFERENCE>V-1</REFERENCE>');
    foreach ($sent() as $v) {
        $read = VoucherReader::read(new SimpleXMLElement('<VOUCHER>'.$v['xml'].'</VOUCHER>'));
        expect($read['balanced'])->toBeTrue();
    }

    // Edit, then cancel.
    app(VoucherService::class)->update($this->company, $jv = Voucher::query()->where('voucher_type', 'journal')->first(),
        VoucherInput::fromArray(VoucherType::Journal, ['date' => '2026-05-05', 'items' => [['ledger_id' => $client, 'dr_cr' => 'dr', 'amount' => '8'], ['ledger_id' => $supplier, 'dr_cr' => 'cr', 'amount' => '8']]]), $this->user);
    runTally($token);
    expect($sent())->toHaveCount(7)->and($sent()[4]['xml'])->toContain('8.00');
    app(VoucherService::class)->cancel($jv->fresh(), 'Wrong', $this->user);
    runTally($token);
    expect($sent()[4]['xml'])->toContain('ISCANCELLED')->and(attention())->toBe([])->and(Voucher::query()->count())->toBe(7);
});

test('our bill changed in tally asks the user, who can take either side', function () {
    $v = saleHere();
    $token = startTally();
    $id = array_key_last($this->tally->vouchers);
    $change = function () use ($id): void {
        $this->tally->vouchers[$id]['xml'] = str_replace(['-590.00', '>500.00<', '>45.00<'], ['-1180.00', '>1000.00<', '>90.00<'], $this->tally->vouchers[$id]['xml']);
        $this->tally->vouchers[$id]['alter'] += 1000;
    };
    $change();
    syncAgain($token);
    expect(array_values(attention()))->toBe(['changed'])->and($v->fresh()->grand_total)->toBe('590.00');

    $link = TallyLink::query()->where('state', 'attention')->first();
    app(Connections::class)->act($link->connection, $link, 'send');
    runTally($token);
    expect(attention())->toBe([])->and($this->tally->vouchers[$id]['xml'])->toContain('-590.00');

    $change();
    syncAgain($token);
    $link = TallyLink::query()->where('state', 'attention')->first();
    app(Connections::class)->act($link->connection, $link, 'tally');
    expect($v->fresh()->grand_total)->toBe('1180.00')->and($link->fresh()->origin)->toBe('tally');
});

test('the same bill on both sides is linked, a different bill with the same number is not', function () {
    $this->party('Balaji Wafers');
    $chair = $this->product('Chair', '18', '100', '10');
    $sale = fn (string $no, string $qty) => app(VoucherService::class)->create($this->company, new VoucherInput(...[
        ...get_object_vars(VoucherInput::fromArray(VoucherType::Sales, ['date' => '2026-04-05', 'party_ledger_id' => Ledger::query()->where('name', 'Balaji Wafers')->value('id'), 'items' => [['product_id' => $chair->id, 'qty' => $qty, 'rate' => '100']]])),
        'voucherNumber' => $no, 'importedNumber' => true]), $this->user);
    $same = $sale('SS/1', '10');
    $other = $sale('SS/2', '3');
    saleInTally($this->tally);
    saleInTally($this->tally, 'SS/2');
    startTally();

    expect(Voucher::query()->count())->toBe(2)->and(count($this->tally->vouchers))->toBe(2)
        ->and(TallyLink::query()->where('record_id', $same->id)->where('kind', 'voucher')->value('state'))->toBe('synced')
        ->and(array_values(attention()))->toBe(['same_number'])->and($other->fresh()->grand_total)->toBe('354.00');

    $link = TallyLink::query()->where('state', 'attention')->first();
    app(Connections::class)->act($link->connection, $link, 'tally');
    expect($other->fresh()->grand_total)->toBe('1180.00')->and(attention())->toBe([]);
});

test('refusals and renumbering by tally are shown to the user', function () {
    saleHere();
    $this->tally->refuse = 'Voucher date is missing.';
    $token = startTally();
    expect(array_keys(attention())[0])->toContain('Voucher date is missing.');

    $this->tally->autoNumber = true;
    $link = TallyLink::query()->where('state', 'attention')->first();
    app(Connections::class)->act($link->connection, $link, 'send');
    runTally($token);
    expect(array_values(attention()))->toBe(['number']);
});

test('a receipt that tally numbers itself is in both, with its number in tally shown', function () {
    $party = $this->party('New Client');
    $this->voucher(VoucherType::Receipt, ['date' => '2026-05-03', 'party_ledger_id' => $party->id, 'cash_bank_ledger_id' => Ledger::system(SystemLedger::Cash)->id, 'items' => [['ledger_id' => $party->id, 'amount' => '500']]], $this->user);
    $this->tally->autoNumber = true;
    startTally();

    expect(attention())->toBe([])->and($this->tally->vouchers)->toHaveCount(1);
    expect(TallyLink::query()->where('kind', 'voucher')->first()->only(['state', 'message']))->toBe(['state' => 'synced', 'message' => 'In Tally this has the number 77.']);
});

test('an entry deleted here but not in tally does not hold up the others when the company is connected again', function () {
    $gone = saleHere();
    $token = startTally();
    app(VoucherService::class)->delete($gone, $this->user);
    expect(array_values(attention()))->toBe(['deleted_here']);

    $c = app(Connections::class);
    $c->disconnect($c->for($this->company));
    $new = saleHere(['date' => '2026-05-09']);
    startTally();

    expect(TallyLink::query()->where('state', 'incoming')->count())->toBe(0)->and(array_values(attention()))->toBe(['deleted_here'])
        ->and(TallyLink::query()->where('record_id', $new->id)->where('kind', 'voucher')->value('state'))->toBe('synced')
        ->and($this->tally->vouchers)->toHaveCount(2);

    // Then the user chooses, and Tally cancels its copy.
    $link = TallyLink::query()->where('state', 'attention')->first();
    $c->act($link->connection, $link, 'cancel');
    app(CurrentCompany::class)->set($this->company);
    $token = pairTally($this->company);
    runTally($token);
    expect(attention())->toBe([])->and(array_values($this->tally->vouchers)[0]['xml'])->toContain('<ISCANCELLED>Yes');
});

test('a locked month and an unknown ledger wait for the user, and go in once fixed', function () {
    saleInTally($this->tally);
    app(MonthLockService::class)->lock($this->company, '2026-04', $this->user);
    startTally();
    expect(array_values(attention()))->toBe(['refused'])->and(Voucher::query()->count())->toBe(0);
    MonthLock::query()->delete();
    $link = TallyLink::query()->where('state', 'attention')->first();
    app(Connections::class)->act($link->connection, $link, 'retry');
    expect(Voucher::query()->count())->toBe(1);
});

test('many entries gone from tally pauses the sync instead of listing them as deleted', function () {
    for ($i = 1; $i <= 25; $i++) {
        saleInTally($this->tally, "SS/{$i}");
    }
    $token = startTally();
    $this->tally->vouchers = [];
    syncAgain($token);
    expect(TallyConnection::query()->first()->status)->toBe('paused')->and(attention())->toBe([])->and(Voucher::query()->count())->toBe(25);
});

test('the pairing code works once, for a short time, and only when the sync is turned on', function () {
    $code = app(Connections::class)->newCode($this->company, $this->user);
    $pair = fn (string $c) => $this->postJson('/api/v1/tally-connector/pair', ['code' => $c, 'device' => 'PC', 'version' => '1']);
    $pair('AAAA-AAAA')->assertStatus(422)->assertJsonPath('code', 'PAIR_CODE_INVALID');
    $pair($code)->assertOk();
    $pair($code)->assertStatus(422);

    $late = app(Connections::class)->newCode($this->company, $this->user);
    $this->travel(16)->minutes();
    $pair($late)->assertStatus(422);

    $this->user->account->update(['tally_sync' => false]);
    expect(fn () => app(Connections::class)->newCode($this->company->fresh(), $this->user))->toThrow(DomainException::class);
});

test('a connector reaches only its own company', function () {
    $token = pairTally($this->company);
    $other = $this->makeUser();
    $other->account->update(['tally_sync' => true]);
    $theirs = $this->makeCompany($other);
    $their = pairTally($theirs);
    $task = TallyConnection::query()->where('company_id', $theirs->id)->first()->tasks()->create(['op' => 'export', 'purpose' => 'first', 'request' => ['kind' => 'ledger'], 'status' => 'sent']);

    tallyPost("tasks/{$task->id}/result", ['error' => 'x'], $token)->assertNotFound();
    expect(TallyTask::query()->withoutGlobalScopes()->find($task->id)->status)->toBe('sent');
    tallyPost('poll', ['tally' => false, 'companies' => []], 'wrong')->assertUnauthorized();
    $this->getJson("/api/v1/companies/{$this->company->id}/ledgers", ['Authorization' => 'Bearer '.$token])->assertUnauthorized();

    app(CurrentCompany::class)->set($this->company);
    app(Connections::class)->disconnect(TallyConnection::query()->first());
    tallyPost('poll', ['tally' => false, 'companies' => []], $token)->assertUnauthorized();
    tallyPost('poll', ['tally' => false, 'companies' => []], $their)->assertOk();
    $other->account->update(['status' => 'suspended']);
    tallyPost('poll', ['tally' => false, 'companies' => []], $their)->assertForbidden();
});

test('the page walks through connecting, reading, checking and syncing', function () {
    saleHere();
    saleInTally($this->tally);
    $this->actingAs($this->user);
    Filament\Facades\Filament::setCurrentPanel('app');
    Filament\Facades\Filament::setTenant($this->company);
    $page = function () {
        // The connector's calls sign the user out of this process.
        $this->actingAs($this->user);

        return Livewire\Livewire::test(TallySync::class);
    };

    $code = $page()->assertSee('three steps')->callAction('code')->assertSee('It works once')->get('code');
    $token = $this->postJson('/api/v1/tally-connector/pair', ['code' => $code, 'device' => 'OFFICE-PC', 'version' => '1'])->json('data.token');
    runTally($token);
    $page()->assertSee('OFFICE-PC')->assertSee('Demo Tally Co')
        ->callAction('choose', ['guid' => FakeTally::GUID, 'sync_from' => '2025-01-01'])->assertNotified()->assertSee('OFFICE-PC')
        ->callAction('choose', ['guid' => FakeTally::GUID, 'sync_from' => '2026-04-01'])->assertSee('Reading Demo Tally Co');
    runTally($token);
    $page()->assertSee('Check before the sync starts')->assertSee('1,180.00')->assertSee('590.00')
        ->mountAction('start')->assertActionDataSet(['ledgers.output_cgst' => 'CGST', 'ledgers.input_igst' => 'IGST', 'ledgers.round_off' => 'Rounded Off', 'ledgers.sales' => null, 'ledgers.purchase' => 'Purchase A/c', 'ledgers.purchase_return' => 'Purchase A/c'])
        ->setActionData(['ledgers.sales' => 'Sales @ 18%'])->callMountedAction()->assertHasNoActionErrors()->assertSee('In both, made in Tally');
    $this->tally->refuse = 'Masters are missing.';
    runTally($token);
    $link = TallyLink::query()->where('state', 'attention')->firstOrFail();
    $page()->assertCanSeeTableRecords([$link])->assertSee('Masters are missing.')->callTableAction('entry_send', $link);
    runTally($token);
    expect(attention())->toBe([])->and(end($this->tally->vouchers)['xml'])->toContain('<LEDGERNAME>Sales @ 18%</LEDGERNAME>')->toContain('<LEDGERNAME>CGST</LEDGERNAME>')
        ->and($this->tally->masters['ledger'])->not->toHaveKey('Output CGST');
    $page()->removeTableFilters()->assertCountTableRecords(2)->callAction('pause')->assertSee('Paused')->callAction('resume')->callAction('disconnect')->assertSee('three steps');

    // A bill from Tally opens read-only while the sync is on.
    $c = TallyConnection::query()->first();
    $c->update(['status' => 'active']);
    $v = Voucher::query()->where('voucher_number', 'SS/1')->first();
    Livewire\Livewire::test(EditSalesInvoice::class, ['record' => $v->id])->assertSee('made in Tally')->assertSee('1,180.00')->assertDontSee('Save changes');

    $this->user->account->update(['tally_sync' => false]);
    Filament\Facades\Filament::setTenant($this->company->fresh());
    expect(TallySync::canAccess())->toBeFalse();
});

test('charges and tds from tally are printed under the tax', function (string $design) {
    $this->tally->ledger('Freight', 'Indirect Incomes');
    $this->tally->voucher('Sales', 'SS/9', '20260406', ['Balaji Wafers' => '-218.00', 'Sales @ 18%' => '100.00', 'CGST' => '9.00', 'SGST' => '9.00', 'Freight' => '100.00'], 'Balaji Wafers',
        ['Chair' => ['1 Nos', '100.00', '100.00', 'Sales @ 18%', '18']]);
    startTally();
    $v = Voucher::query()->first();
    $pdf = app(VoucherPdf::class);
    $data = $pdf->viewData($this->company, $v);
    expect($data['v']->items)->toHaveCount(1)->and($data['charges'])->toHaveCount(1)->and($data['hsn'])->toHaveCount(1);
    $html = view(InvoiceDesigns::ALL[$design][2], $data + ['frame' => null, 'headerHtml' => ''])->render();
    expect($html)->toContain('Freight')->toContain('218.00');
    Sanctum::actingAs($this->user);
    $this->getJson("/api/v1/companies/{$this->company->id}/sales-invoices/{$v->id}")->assertOk()->assertJsonPath('data.managed_in_tally', true)->assertJsonPath('data.items.1.is_other_charge', true);
})->with(fn () => ['classic', 'modern', 'compact', 'tally', 'miracle']);

test('only the platform admin turns the sync on for a subscriber', function () {
    $admin = User::factory()->create(['is_platform_admin' => true]);
    saleInTally($this->tally);
    startTally();
    expect(Voucher::query()->first()->isManagedInTally())->toBeTrue();
    app(SubscriberAdmin::class)->setTallySync($admin, $this->user->account, false);
    expect(Voucher::query()->first()->isManagedInTally())->toBeFalse()->and(TallyConnection::query()->first()->status)->toBe('off');
    expect($this->user->account->fresh()->tally_sync)->toBeFalse();
    app(SubscriberAdmin::class)->setTallySync($this->user, $this->user->account, true);
})->throws(DomainException::class);

test('the connector downloads from our own site, because the GitHub repository is private', function () {
    $this->actingAs($this->user);
    Filament\Facades\Filament::setCurrentPanel('app');
    Filament\Facades\Filament::setTenant($this->company);
    config(['billing.tally_connector_file' => 'downloads/not-there-yet.exe']);
    Livewire\Livewire::test(TallySync::class)->assertSee('The download is being prepared')->assertDontSee('Download for Windows');
    config(['billing.tally_connector_file' => 'robots.txt']);
    Livewire\Livewire::test(TallySync::class)->assertSee('Download for Windows')->assertSeeHtml('href="'.asset('robots.txt').'"');
});
