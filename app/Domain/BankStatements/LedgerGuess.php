<?php

declare(strict_types=1);

namespace App\Domain\BankStatements;

use App\Actions\Masters\LedgerActions;
use App\Enums\SystemLedger;
use App\Enums\VoucherStatus;
use App\Models\AccountGroup;
use App\Models\BankStatementLine;
use App\Models\Ledger;

/** Suggests the other ledger of a bank entry: what was chosen for it last time, else a name found in its text. */
final class LedgerGuess
{
    /** @var array<string, int|null> */
    private array $past = [];

    /** @var list<array{id: int, name: string, mobile: string}>|null */
    private ?array $names = null;

    public function for(Ledger $bank, string $narration, bool $deposit): ?int
    {
        return $this->fromPast(self::key($narration, $deposit)) ?? $this->fromName($bank, $narration) ?? $this->fromKind($narration, $deposit);
    }

    /** Same kind of entry = same text once numbers and references are left out. */
    public static function key(string $narration, bool $deposit): string
    {
        $words = [];
        foreach (preg_split('/[^a-z0-9@.]+/i', strtoupper($narration)) ?: [] as $word) {
            if ($word !== '' && preg_match('/\d/', $word) !== 1) {
                $words[] = $word;
            }
        }
        $text = implode(' ', $words);

        return strlen($text) < 4 ? '' : ($deposit ? 'D ' : 'W ').substr($text, 0, 58);
    }

    private function fromPast(string $key): ?int
    {
        if ($key === '') {
            return null;
        }
        if (! array_key_exists($key, $this->past)) {
            // The voucher is asked, not the line: the user may have moved the entry out of Suspense since.
            $line = BankStatementLine::query()->where('match_key', $key)->where('status', BankStatementLine::IMPORTED)
                ->whereHas('voucher', fn ($q) => $q->where('status', VoucherStatus::Posted->value)
                    ->whereHas('items', fn ($i) => $i->whereNotNull('ledger_id')->whereNotIn('ledger_id', self::suspenseIds())))
                ->with('voucher.items')->latest('id')->first();
            $items = $line?->voucher?->items;
            $id = $items !== null && $items->count() === 1 ? (int) $items->first()?->ledger_id : null;
            $this->past[$key] = $id !== null && Ledger::query()->whereKey($id)->where('is_active', true)->exists() ? $id : null;
        }

        return $this->past[$key];
    }

    private function fromName(Ledger $bank, string $narration): ?int
    {
        // Banks cut names and break them over lines, so only letters are compared.
        $all = self::letters($narration);
        $parts = array_filter(array_map(self::letters(...), preg_split('/[^a-z .&]+/i', $narration) ?: []), fn (string $p): bool => strlen($p) >= 8);
        $digits = (string) preg_replace('/\D+/', ' ', $narration);
        $best = null;
        $length = 0;
        foreach ($this->names() as $l) {
            if ($l['id'] === $bank->id) {
                continue;
            }
            if ($l['mobile'] !== '' && str_contains($digits, $l['mobile'])) {
                return $l['id'];
            }
            $n = strlen($l['name']);
            $hit = $n >= 5 && str_contains($all, $l['name']) ? $n : 0;
            foreach ($hit === 0 ? $parts : [] as $p) {
                if (str_starts_with($l['name'], $p)) {
                    $hit = max($hit, strlen($p));
                }
            }
            if ($hit > $length) {
                $best = $l['id'];
                $length = $hit;
            }
        }

        return $best;
    }

    private function fromKind(string $narration, bool $deposit): ?int
    {
        if (preg_match('/\b(ATM|ATW|NWD|EAW|CASH (WDL|WITHDRAWAL|DEP|DEPOSIT)|(BY|TO|SELF) CASH|CASH[- ]SELF)\b/i', $narration) === 1) {
            return Ledger::system(SystemLedger::Cash)->id;
        }
        if (preg_match('/\b(CHRG?S?|CHARGES?|CHG|FEES?|COMM(ISSION)?)\b/i', $narration) === 1 && ! $deposit) {
            return $this->named(['bankcharge', 'bankchgs', 'bankcommission']);
        }
        if (preg_match('/\bINT(EREST)?\b/i', $narration) === 1) {
            return $deposit ? $this->named(['interestreceived', 'bankinterest', 'interestincome']) : $this->named(['interestpaid', 'bankinterest', 'interestexpense']);
        }

        return null;
    }

    /** @param list<string> $names */
    private function named(array $names): ?int
    {
        foreach ($names as $name) {
            foreach ($this->names() as $l) {
                if (str_contains(strtolower($l['name']), $name)) {
                    return $l['id'];
                }
            }
        }

        return null;
    }

    /** @return list<array{id: int, name: string, mobile: string}> */
    private function names(): array
    {
        return $this->names ??= array_values(Ledger::query()->where('is_active', true)->where('is_system', false)->whereNotIn('id', self::suspenseIds())
            ->get(['id', 'name', 'mobile'])->map(fn (Ledger $l): array => ['id' => $l->id, 'name' => self::letters($l->name), 'mobile' => (string) $l->mobile])->all());
    }

    private static function letters(string $text): string
    {
        return strtoupper((string) preg_replace('/[^a-z]/i', '', $text));
    }

    /** @return list<int> */
    private static function suspenseIds(): array
    {
        $group = AccountGroup::idForKey('suspense');

        return array_values(Ledger::query()->where('group_id', $group)->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /** Entries without a chosen ledger are kept here until someone moves them. */
    public static function suspense(): Ledger
    {
        $group = AccountGroup::idForKey('suspense') ?: AccountGroup::idForKey('current_liabilities');

        $ledger = Ledger::query()->where('name', 'Suspense A/c')->first() ?? Ledger::query()->where('group_id', $group)->where('name', 'like', '%suspense%')->first();
        if ($ledger !== null) {
            return $ledger;
        }
        $deleted = Ledger::onlyTrashed()->where('name', 'Suspense A/c')->first();
        if ($deleted !== null) {
            $deleted->restore();

            return $deleted;
        }

        return app(LedgerActions::class)->save(['name' => 'Suspense A/c', 'group_id' => $group, 'opening_balance' => '0', 'opening_type' => 'dr']);
    }
}
