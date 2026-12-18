<?php

declare(strict_types=1);

use App\Domain\Reports\FinalStatement;
use App\Enums\VoucherType;
use App\Models\AccountGroup;
use App\Models\Ledger;
use App\Support\Tenancy\CurrentCompany;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * T-140 known answers: Tally and Miracle P&L / Balance Sheet.
 * Books: capital 1,00,000 Cr, cash 1,00,000 Dr; job-work income 10,000 (direct), rent 3,000
 * (indirect), TDS receivable 500 put under Duties & Taxes (a liability group with a debit balance).
 * Gross profit 10,000; net profit 7,000.
 */
beforeEach(function () {
    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    $this->cash = Ledger::query()->where('group_id', AccountGroup::idForKey('cash_in_hand'))->firstOrFail();
    $this->cash->update(['opening_balance' => '100000', 'opening_type' => 'dr']);
    $this->capital = Ledger::query()->create(['name' => 'Owner Capital', 'group_id' => AccountGroup::idForKey('capital'), 'opening_balance' => '100000', 'opening_type' => 'cr']);
    $this->job = Ledger::query()->create(['name' => 'Jobwork Income', 'group_id' => AccountGroup::idForKey('direct_income')]);
    $this->rent = Ledger::query()->create(['name' => 'Shed Rent', 'group_id' => AccountGroup::idForKey('indirect_expenses')]);
    $this->tds = Ledger::query()->create(['name' => 'TDS Receivable', 'group_id' => AccountGroup::idForKey('duties_taxes')]);
    $j = fn (Ledger $dr, Ledger $cr, string $amt) => $this->voucher(VoucherType::Journal, ['date' => '2026-12-12', 'items' => [
        ['ledger_id' => $dr->id, 'dr_cr' => 'dr', 'amount' => $amt], ['ledger_id' => $cr->id, 'dr_cr' => 'cr', 'amount' => $amt],
    ]]);
    $j($this->cash, $this->job, '10000');
    $j($this->rent, $this->cash, '3000');
    $j($this->tds, $this->cash, '500');
    $this->fs = app(FinalStatement::class);
});

/** @param list<array<string, mixed>> $blocks @return array<string, ?string> name => amount */
function blocks(array $blocks): array
{
    return array_column($blocks, 'amount', 'name');
}

it('builds the Tally P&L with trading part, gross profit c/o and b/f', function () {
    $st = $this->fs->profitLoss('2026-04-01', '2027-03-31', FinalStatement::options([]));
    [$trading, $pl] = $st['sections'];

    expect($st['format'])->toBe('tally')
        ->and($trading['title'])->toBe('Trading Account')
        ->and(blocks($trading['left']))->toMatchArray(['Opening Stock' => '0.00', 'Gross Profit c/o' => '10000.00'])
        ->and(blocks($trading['right']))->toMatchArray(['Direct Income' => '10000.00'])
        ->and($trading['left_total'])->toBe('10000.00')->and($trading['right_total'])->toBe('10000.00')
        ->and(blocks($pl['left']))->toMatchArray(['Indirect Expenses' => '3000.00', 'Nett Profit' => '7000.00'])
        ->and(blocks($pl['right']))->toMatchArray(['Gross Profit b/f' => '10000.00'])
        ->and($pl['left_total'])->toBe('10000.00')->and($pl['right_total'])->toBe('10000.00');

    $rent = collect($pl['left'])->firstWhere('name', 'Indirect Expenses');
    expect($rent['lines'][0])->toMatchArray(['name' => 'Shed Rent', 'amount' => '3000.00', 'ledger_id' => $this->rent->id]);

    $condensed = $this->fs->profitLoss('2026-04-01', '2027-03-31', FinalStatement::options(['detail' => 'condensed', 'percent' => '1']));
    $ie = collect($condensed['sections'][1]['left'])->firstWhere('name', 'Indirect Expenses');
    expect($ie['lines'])->toBe([])->and($ie['percent'])->toBe('30.00');
});

it('builds the Miracle P&L: income left, expense right, profit transferred to capital', function () {
    $st = $this->fs->profitLoss('2026-04-01', '2027-03-31', FinalStatement::options(['style' => 'miracle']));

    expect($st['sections'])->toHaveCount(1)
        ->and($st['left_title'])->toBe('Income Particulars')
        ->and(blocks($st['sections'][0]['left']))->toBe(['Direct Income' => '10000.00'])
        ->and(blocks($st['sections'][0]['right']))->toBe(['Indirect Expenses' => '3000.00', 'Net Profit' => '7000.00'])
        ->and($st['sections'][0]['left_total'])->toBe('10000.00')->and($st['sections'][0]['right_total'])->toBe('10000.00');

    $np = collect($st['sections'][0]['right'])->firstWhere('name', 'Net Profit');
    expect(array_column($np['lines'], 'name'))->toBe(['Transfer To Capital A/c', 'Owner Capital (Capital Share 100.00 %)'])
        ->and($np['lines'][1]['amount'])->toBe('7000.00')
        ->and($np['total_label'])->toBe('(Total Net Profit)');

    $gp = $this->fs->profitLoss('2026-04-01', '2027-03-31', FinalStatement::options(['style' => 'miracle', 'gross_profit' => '1', 'scale' => 'thousands']));
    expect($gp['sections'])->toHaveCount(2)
        ->and(blocks($gp['sections'][0]['right']))->toMatchArray(['Gross Profit' => '10.00'])
        ->and($gp['scale_label'])->toBe('₹ in thousands');
});

it('builds the Tally Balance Sheet: P&L A/c lines and a debit liability group on the assets side', function () {
    $st = $this->fs->balanceSheet('2027-03-31', FinalStatement::options(['expand' => '1']));
    $s = $st['sections'][0];

    expect(blocks($s['left']))->toMatchArray(['Capital Account' => '100000.00', 'Profit & Loss A/c' => '7000.00'])
        ->and(blocks($s['right']))->toMatchArray(['Current Liabilities' => '500.00', 'Current Assets' => '106500.00'])
        ->and($s['left_total'])->toBe('107000.00')->and($s['right_total'])->toBe('107000.00')
        ->and(array_key_exists('Difference in opening balances', blocks($s['left'])))->toBeFalse();

    $pl = collect($s['left'])->firstWhere('name', 'Profit & Loss A/c');
    expect(array_column($pl['lines'], 'amount', 'name'))->toBe(['Opening Balance' => null, 'Current Period' => '7000.00', 'Less: Transferred' => null]);

    $ca = collect($s['right'])->firstWhere('name', 'Current Assets');
    expect(array_column($ca['lines'], 'name'))->toContain('Cash-in-Hand')->toContain($this->cash->name);
});

it('builds the Miracle Balance Sheet with profit added to capital', function () {
    $st = $this->fs->balanceSheet('2027-03-31', FinalStatement::options(['style' => 'miracle']));
    $s = $st['sections'][0];

    expect(blocks($s['left']))->toBe(['Capital Account' => '107000.00'])
        ->and(blocks($s['right']))->toMatchArray(['Duties & Taxes' => '500.00', 'Cash-in-Hand' => '106500.00'])
        ->and($s['left_total'])->toBe('107000.00')->and($s['right_total'])->toBe('107000.00')
        ->and($st['amount_label'])->toBe('From 01/04/2026 To 31/03/2027');

    $off = $this->fs->balanceSheet('2027-03-31', FinalStatement::options(['style' => 'miracle', 'profit_to_capital' => '0']));
    expect(blocks($off['sections'][0]['left']))->toBe(['Capital Account' => '100000.00', 'Net Profit' => '7000.00']);
});

it('serves the formats over the API with PDF and Excel', function () {
    app(CurrentCompany::class)->set(null);
    Sanctum::actingAs($this->user);
    $base = '/api/v1/companies/'.$this->company->id.'/reports/';

    $this->getJson($base.'balance-sheet?fy=2026-27&style=miracle&layout=vertical')->assertOk()
        ->assertJsonPath('meta.statement.format', 'miracle')
        ->assertJsonPath('meta.statement.options.layout', 'vertical')
        ->assertJsonPath('meta.totals.assets', '107000.00');
    $this->getJson($base.'profit-loss?fy=2026-27&style=excel')->assertStatus(422);

    foreach (['tally', 'miracle'] as $format) {
        foreach (['profit-loss', 'balance-sheet'] as $key) {
            $pdf = $this->get($base.$key.'?fy=2026-27&percent=1&style='.$format.'&export=pdf')->assertOk();
            expect(substr((string) $pdf->getContent(), 0, 4))->toBe('%PDF');
        }
    }

    $res = $this->get($base.'profit-loss?fy=2026-27&style=tally&export=xlsx')->assertOk();
    $file = tempnam(sys_get_temp_dir(), 'st').'.xlsx';
    file_put_contents($file, $res->streamedContent());
    $ws = IOFactory::load($file)->getActiveSheet();
    @unlink($file);
    expect($ws->getCell('A1')->getValue())->toBe($this->company->name)
        ->and($ws->getCell('A3')->getValue())->toBe('Profit & Loss A/c')
        ->and($ws->getCell('A7')->getValue())->toBe('Trading Account');
});
