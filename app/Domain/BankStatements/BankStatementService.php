<?php

declare(strict_types=1);

namespace App\Domain\BankStatements;

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\SubscriberAdmin;
use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\AccountGroup;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;

/**
 * Bank statement import (module 25, T-231): read a PDF of any bank, show its entries, save them as receipts and
 * payments. Only for the platform admin and group admins, who work in a subscriber's books by impersonating.
 */
final class BankStatementService
{
    public const NOT_ALLOWED = 'Only an admin or group admin can import bank statements.';

    private const WRONG_PASSWORD = 'That password did not open the PDF. Check it and try again. Capital and small letters matter.';

    /** A payment entered by hand is often dated some days before the bank shows it. */
    private const DAYS_APART = 5;

    private const CHEQUE_DAYS_APART = 90;

    public function __construct(
        private readonly StatementParser $parser,
        private readonly PasswordBook $passwords,
        private readonly VoucherService $vouchers,
    ) {}

    /** The admin behind this request, or null for a subscriber's own login. */
    public static function admin(): ?User
    {
        $user = auth()->user();
        $admin = SubscriberAdmin::currentImpersonator() ?? ($user instanceof User ? $user : null);

        return $admin?->isAdmin() ? $admin : null;
    }

    public static function allowed(): bool
    {
        return self::admin() !== null;
    }

    /**
     * Bank ledgers of the current company.
     *
     * @return Collection<int, Ledger>
     */
    public static function accounts(): Collection
    {
        $group = AccountGroup::query()->where('system_key', 'bank_accounts')->first();

        return Ledger::query()->whereIn('group_id', $group?->descendantIds() ?? [])->orderBy('name')->get();
    }

    /** Takes a PDF from the local disk. The result has status "locked" when the PDF needs a password from the user. */
    public function start(Company $company, Ledger $bank, string $path, string $fileName, #[SensitiveParameter] ?string $password = null): BankStatement
    {
        $admin = $this->authorize();
        $disk = Storage::disk('local');
        $keep = false;
        try {
            if (! self::accounts()->contains('id', $bank->id)) {
                throw new DomainException('Choose a bank account.', 'VALIDATION_FAILED', ['ledger_id' => ['Choose a bank account.']]);
            }
            if (! str_contains(substr((string) $disk->get($path), 0, 1024), '%PDF-')) {
                throw new DomainException('Choose a PDF file.', 'VALIDATION_FAILED', ['file' => ['Choose a PDF file.']]);
            }
            $this->dropForgotten();
            $statement = new BankStatement([
                'ledger_id' => $bank->id, 'user_id' => $admin->id, 'file_name' => mb_substr($fileName, 0, 200),
                'file_path' => $path, 'status' => BankStatement::LOCKED,
            ]);
            $opened = $this->read($company, $bank, $statement, $password);
            if (! $opened) {
                $statement->save();
                $keep = true;
            }

            return $statement;
        } finally {
            if (! $keep) {
                $disk->delete($path);
            }
        }
    }

    /** Reads a waiting PDF with the password the user typed. */
    public function unlock(Company $company, BankStatement $statement, #[SensitiveParameter] string $password): BankStatement
    {
        $this->authorize();
        $path = $statement->file_path;
        if ($statement->status !== BankStatement::LOCKED || $path === null || ! Storage::disk('local')->exists($path)) {
            throw new DomainException('This file is no longer waiting. Choose the PDF again.', 'STATEMENT_GONE');
        }
        try {
            $opened = $this->read($company, $statement->ledger()->firstOrFail(), $statement, $password);
        } catch (DomainException $e) {
            // Opened, but nothing can be read from it: another password will not help.
            Storage::disk('local')->delete($path);
            $statement->delete();
            throw $e;
        }
        if (! $opened) {
            throw new DomainException(self::WRONG_PASSWORD, 'PDF_PASSWORD_WRONG', ['password' => [self::WRONG_PASSWORD]]);
        }
        Storage::disk('local')->delete($path);

        return $statement;
    }

    /** False when no password opens the file. */
    private function read(Company $company, Ledger $bank, BankStatement $statement, #[SensitiveParameter] ?string $password): bool
    {
        @set_time_limit(120);
        $content = (string) Storage::disk('local')->get((string) $statement->file_path);
        $typed = $password === null ? [] : array_values(array_unique([$password, trim($password)]));
        $pdf = StatementPdf::open($content, $typed !== [] ? $typed : $this->passwords->candidates($company, $bank));
        if ($pdf === null) {
            return false;
        }
        $parsed = $this->parser->parse($pdf);
        $first = $pdf->firstPage();

        DB::transaction(function () use ($company, $bank, $statement, $parsed, $first, $pdf): void {
            $other = PasswordBook::isOtherAccount($bank, $first);
            $statement->fill([
                'status' => BankStatement::REVIEW, 'file_path' => null, 'from_date' => $parsed['from'], 'to_date' => $parsed['to'],
                'opening' => $parsed['opening'], 'closing' => $parsed['closing'], 'account_mismatch' => $other,
            ])->save();
            $this->saveLines($bank, $statement, $parsed['lines']);
            if (! $other) {
                $this->passwords->learn($company, $bank, $pdf->password, $first);
            }
        });

        return true;
    }

    /** @param list<array{date: string, narration: string, reference: ?string, withdrawal: string, deposit: string, balance: ?string, balance_ok: ?bool}> $lines */
    private function saveLines(Ledger $bank, BankStatement $statement, array $lines): void
    {
        $guess = new LedgerGuess;
        $seen = [];
        $rows = [];
        foreach ($lines as $n => $line) {
            $deposit = Money::of($line['deposit'])->isPositive();
            // With a balance the entry is unique; without one the text is needed. Equal entries are counted.
            $print = implode('|', [$bank->id, $line['date'], $line['withdrawal'], $line['deposit'], $line['balance'] ?? preg_replace('/[^a-z0-9]/i', '', $line['narration'])]);
            $seen[$print] = ($seen[$print] ?? 0) + 1;
            $rows[] = new BankStatementLine($line + [
                'statement_id' => $statement->id, 'ledger_id' => $bank->id, 'line_no' => $n + 1,
                'fingerprint' => sha1($print.'|'.$seen[$print]), 'match_key' => LedgerGuess::key($line['narration'], $deposit),
                'counter_ledger_id' => $guess->for($bank, $line['narration'], $deposit),
            ]);
        }
        $this->compareWithBooks($bank, $rows);
        foreach ($rows as $row) {
            $row->save();
        }
    }

    /**
     * Marks entries that are already in the books: saved from an earlier statement, or entered by hand.
     *
     * @param  list<BankStatementLine>  $lines
     */
    private function compareWithBooks(Ledger $bank, array $lines): void
    {
        $posted = fn ($q) => $q->where('status', VoucherStatus::Posted->value);
        $known = [];
        foreach (array_chunk(array_map(fn (BankStatementLine $l): string => $l->fingerprint, $lines), 500) as $prints) {
            $known += BankStatementLine::query()->where('ledger_id', $bank->id)->whereIn('fingerprint', $prints)->whereHas('voucher', $posted)->pluck('voucher_id', 'fingerprint')->all();
        }
        $used = array_fill_keys(BankStatementLine::query()->where('ledger_id', $bank->id)->whereHas('voucher', $posted)->pluck('voucher_id')->all(), true);

        $dates = array_map(fn (BankStatementLine $l): string => $l->date->toDateString(), $lines);
        $entries = LedgerEntry::query()->with('voucher')->where('ledger_id', $bank->id)
            ->whereBetween('date', [CarbonImmutable::parse(min($dates))->subDays(self::CHEQUE_DAYS_APART)->toDateString(), CarbonImmutable::parse(max($dates))->addDays(self::DAYS_APART)->toDateString()])
            ->orderBy('date')->orderBy('id')->get();
        $byAmount = [];
        foreach ($entries as $e) {
            $side = Money::of($e->debit)->isPositive() ? 'D'.$e->debit : 'W'.$e->credit;
            $byAmount[$side][] = $e;
        }

        foreach ($lines as $line) {
            if (isset($known[$line->fingerprint])) {
                $line->fill(['status' => BankStatementLine::DUPLICATE, 'voucher_id' => $known[$line->fingerprint], 'selected' => false]);

                continue;
            }
            $best = null;
            $bestDays = null;
            foreach ($byAmount[($line->isDeposit() ? 'D' : 'W').$line->amount()] ?? [] as $e) {
                if (isset($used[$e->voucher_id])) {
                    continue;
                }
                $days = (int) abs($e->date->diffInDays($line->date));
                $number = ltrim((string) ($e->voucher->cheque_no ?: $e->voucher->reference_no), '0');
                $sameNumber = strlen($number) >= 4 && str_contains($line->reference.' '.$line->narration, $number);
                if ($days <= ($sameNumber ? self::CHEQUE_DAYS_APART : self::DAYS_APART) && ($bestDays === null || ($sameNumber ? -1 : $days) < $bestDays)) {
                    $best = $e;
                    $bestDays = $sameNumber ? -1 : $days;
                }
            }
            if ($best !== null) {
                $used[$best->voucher_id] = true;
                $line->fill(['status' => BankStatementLine::MATCHED, 'voucher_id' => $best->voucher_id, 'selected' => false]);
            }
        }
    }

    /**
     * Changes the ledger or the tick of an entry. A ledger also goes to the other entries of the same kind that have none.
     *
     * @param  array{counter_ledger_id?: int|null, selected?: bool}  $data
     */
    public function change(BankStatementLine $line, array $data): BankStatementLine
    {
        $this->authorize();
        if ($line->status === BankStatementLine::IMPORTED) {
            throw new DomainException('This entry is already saved. Change it from its voucher.', 'VALIDATION_FAILED');
        }
        if (array_key_exists('counter_ledger_id', $data)) {
            $id = $data['counter_ledger_id'];
            if ($id !== null && ($id === $line->ledger_id || Ledger::query()->whereKey($id)->doesntExist())) {
                throw new DomainException('Choose a ledger from the list.', 'VALIDATION_FAILED', ['counter_ledger_id' => ['Choose a ledger from the list.']]);
            }
            $line->counter_ledger_id = $id;
            if ($id !== null && $line->match_key !== '') {
                BankStatementLine::query()->where('statement_id', $line->statement_id)->where('match_key', $line->match_key)
                    ->whereNull('counter_ledger_id')->where('status', '!=', BankStatementLine::IMPORTED)->update(['counter_ledger_id' => $id]);
            }
        }
        if (isset($data['selected'])) {
            if ($data['selected'] && $line->status === BankStatementLine::DUPLICATE) {
                throw new DomainException('This entry was already saved from an earlier statement.', 'VALIDATION_FAILED');
            }
            $line->selected = $data['selected'];
        }
        $line->error = null;
        $line->save();

        return $line;
    }

    /**
     * One ledger for all the chosen entries. Entries already saved from this statement are moved in their voucher too;
     * one that cannot be moved (a locked month, say) keeps its reason and does not stop the others.
     *
     * @param  list<int>  $lineIds
     * @return array{changed: int, skipped: int, failed: int}
     */
    public function assign(Company $company, BankStatement $statement, array $lineIds, int $ledgerId, ?User $user): array
    {
        $this->authorize();
        if ($ledgerId === $statement->ledger_id || Ledger::query()->whereKey($ledgerId)->doesntExist()) {
            throw new DomainException('Choose a ledger from the list.', 'VALIDATION_FAILED', ['counter_ledger_id' => ['Choose a ledger from the list.']]);
        }
        @set_time_limit(300);
        $out = ['changed' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($statement->lines()->whereKey($lineIds)->with('voucher.items')->get() as $line) {
            if ($line->status !== BankStatementLine::IMPORTED && ! $line->selected) {
                $out['skipped']++; // not going to be saved, so a ledger would do nothing

                continue;
            }
            try {
                DB::transaction(function () use ($company, $line, $ledgerId, $user): void {
                    if ($line->status === BankStatementLine::IMPORTED) {
                        $this->moveSaved($company, $line, $ledgerId, $user);
                    }
                    $line->fill(['counter_ledger_id' => $ledgerId, 'error' => null])->save();
                });
                $out['changed']++;
            } catch (DomainException $e) {
                $line->refresh()->fill(['error' => mb_substr($e->getMessage(), 0, 300)])->save();
                $out['failed']++;
            }
        }

        return $out;
    }

    /** Puts another ledger in the voucher of a saved entry; everything else in the voucher stays. */
    private function moveSaved(Company $company, BankStatementLine $line, int $ledgerId, ?User $user): void
    {
        $voucher = $line->voucher ?? throw new DomainException('Its voucher was deleted.', 'VALIDATION_FAILED');
        $item = $voucher->items->first();
        if ($item === null || $voucher->items->count() > 1) {
            throw new DomainException('This voucher has more than one ledger. Change it in the voucher.', 'VALIDATION_FAILED');
        }
        if ($item->ledger_id === $ledgerId) {
            return;
        }
        if (! empty($item->allocations)) {
            throw new DomainException('This entry is settled against bills. Change it in the voucher.', 'VALIDATION_FAILED');
        }
        $this->vouchers->update($company, $voucher, VoucherInput::fromArray($voucher->voucher_type, [
            'date' => $voucher->date->toDateString(),
            'cash_bank_ledger_id' => $voucher->cash_bank_ledger_id,
            'payment_mode' => $voucher->payment_mode?->value,
            'reference_no' => $voucher->reference_no,
            'reference_date' => $voucher->reference_date?->toDateString(),
            'cheque_no' => $voucher->cheque_no,
            'cheque_date' => $voucher->cheque_date?->toDateString(),
            'narration' => $voucher->narration,
            'items' => [['ledger_id' => $ledgerId, 'amount' => (string) $item->line_total, 'description' => $item->description, 'narration' => $item->narration]],
        ]), $user);
    }

    /**
     * Chooses which entries Save takes. Entries that are saved already stay as they are.
     *
     * @param  list<int>  $lineIds
     */
    public function choose(BankStatement $statement, array $lineIds, bool $selected): int
    {
        $this->authorize();

        return $statement->lines()->whereKey($lineIds)->whereNotIn('status', [BankStatementLine::IMPORTED, BankStatementLine::DUPLICATE])->update(['selected' => $selected, 'error' => null]);
    }

    /**
     * Saves the ticked entries: money in as receipts, money out as payments. Each entry stands alone, so one that is
     * refused (a locked month, say) keeps its reason and does not stop the others. Safe to run again.
     *
     * @return array{imported: int, failed: int, suspense: int}
     */
    public function import(Company $company, BankStatement $statement, ?User $user): array
    {
        $this->authorize();
        if ($statement->status === BankStatement::LOCKED) {
            throw new DomainException('Enter the password of this PDF first.', 'PDF_PASSWORD_REQUIRED');
        }
        @set_time_limit(300);
        $result = Cache::lock('bank-statement-'.$statement->ledger_id, 300)->get(function () use ($company, $statement, $user): array {
            $bank = $statement->ledger()->firstOrFail();
            $out = ['imported' => 0, 'failed' => 0, 'suspense' => 0];
            $lines = $statement->lines()->where('selected', true)->where('status', '!=', BankStatementLine::IMPORTED)->get();
            $this->skipSavedMeanwhile($bank, $lines);
            foreach ($lines as $line) {
                if (! $line->selected) {
                    continue;
                }
                try {
                    $suspense = $line->counter_ledger_id === null;
                    DB::transaction(function () use ($company, $bank, $line, $user, $suspense): void {
                        $ledgerId = $suspense ? LedgerGuess::suspense()->id : (int) $line->counter_ledger_id;
                        $voucher = $this->vouchers->create($company, self::voucher($bank, $line, $ledgerId), $user);
                        $line->fill(['status' => BankStatementLine::IMPORTED, 'voucher_id' => $voucher->id, 'error' => null])->save();
                    });
                    $out['imported']++;
                    $out['suspense'] += $suspense ? 1 : 0;
                } catch (DomainException $e) {
                    $line->fill(['error' => mb_substr($e->getMessage(), 0, 300)])->save();
                    $out['failed']++;
                }
            }
            if ($statement->lines()->where('selected', true)->where('status', '!=', BankStatementLine::IMPORTED)->doesntExist()) {
                $statement->update(['status' => BankStatement::DONE]);
            }

            return $out;
        });
        if (! is_array($result)) {
            throw new DomainException('This bank account is being imported right now. Wait a minute and check again.', 'IMPORT_RUNNING');
        }

        return $result;
    }

    /**
     * The same statement can be open twice: entries saved from the other one since then are not saved again.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     */
    private function skipSavedMeanwhile(Ledger $bank, Collection $lines): void
    {
        foreach ($lines->where('status', BankStatementLine::NEW) as $line) {
            $voucher = BankStatementLine::query()->where('ledger_id', $bank->id)->where('fingerprint', $line->fingerprint)->whereKeyNot($line->id)
                ->where('status', BankStatementLine::IMPORTED)->whereHas('voucher', fn ($q) => $q->where('status', VoucherStatus::Posted->value))->value('voucher_id');
            if ($voucher !== null) {
                $line->fill(['status' => BankStatementLine::DUPLICATE, 'voucher_id' => $voucher, 'selected' => false])->save();
            }
        }
    }

    private static function voucher(Ledger $bank, BankStatementLine $line, int $ledgerId): VoucherInput
    {
        $cheque = preg_match('/\b(CHQ|CHEQUE|CLG|CTS|CLEARING)\b/i', $line->narration) === 1 && preg_match('/\b\d{6}\b/', $line->reference.' '.$line->narration, $m) === 1 ? $m[0] : null;

        return VoucherInput::fromArray($line->isDeposit() ? VoucherType::Receipt : VoucherType::Payment, [
            'date' => $line->date->toDateString(),
            'cash_bank_ledger_id' => $bank->id,
            'payment_mode' => $cheque !== null ? 'cheque' : (preg_match('/\bUPI\b/i', $line->narration) === 1 ? 'upi' : 'bank'),
            'reference_no' => $line->reference,
            'cheque_no' => $cheque,
            'narration' => $line->narration,
            'client_uuid' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'bank-statement-line:'.$line->id)->toString(),
            'items' => [['ledger_id' => $ledgerId, 'amount' => $line->amount()]],
        ]);
    }

    /** Forgets a statement. Vouchers saved from it stay. */
    public function discard(BankStatement $statement): void
    {
        $this->authorize();
        if ($statement->lines()->where('status', BankStatementLine::IMPORTED)->exists()) {
            throw new DomainException('Entries of this statement are already saved, so it is kept.', 'VALIDATION_FAILED');
        }
        if ($statement->file_path !== null) {
            Storage::disk('local')->delete($statement->file_path);
        }
        $statement->delete();
    }

    /** PDFs that waited a day for a password. */
    private function dropForgotten(): void
    {
        foreach (BankStatement::query()->where('status', BankStatement::LOCKED)->where('created_at', '<', now()->subDay())->get() as $old) {
            Storage::disk('local')->delete((string) $old->file_path);
            $old->delete();
        }
    }

    private function authorize(): User
    {
        return self::admin() ?? throw new DomainException(self::NOT_ALLOWED, 'FORBIDDEN');
    }
}
