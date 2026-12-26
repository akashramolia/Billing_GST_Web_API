<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Domain\BankStatements\BankStatementService;
use App\Domain\Exceptions\DomainException;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Support\Records;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Ledger;
use App\Models\User;
use App\Support\Money;
use App\Support\TmpUpload;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/** Bank Book → Import bank statement (module 25, T-231). Admins and group admins only. */
class ImportBankStatement extends Page implements HasForms
{
    use InteractsWithForms;
    use LimitedPage;

    protected static ?string $slug = 'bank-book/import';

    protected static ?string $title = 'Import bank statement';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.pages.import-bank-statement';

    /** @var array<string, mixed> */
    public array $data = [];

    /** Bank account picked on the Bank Book. */
    #[Url]
    public ?int $account = null;

    #[Url(as: 'statement')]
    public ?int $statementId = null;

    /** Emptied after every try. */
    public string $password = '';

    public string $passwordError = '';

    /** Shows only the entries with all these words in them. */
    public string $search = '';

    /** @var list<int|string> entries picked for "Assign ledger" */
    public array $picked = [];

    /** Ledger for all picked entries. */
    public string $head = '';

    public static function roleNeeds(): string
    {
        return Permissions::OWNER;
    }

    public static function canAccess(): bool
    {
        return Access::owner() && BankStatementService::allowed();
    }

    public function mount(): void
    {
        $accounts = BankStatementService::accounts();
        $this->getSchema('form')?->fill(['ledger_id' => $accounts->contains('id', $this->account) ? $this->account : ($accounts->count() === 1 ? $accounts->first()?->id : null)]);
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [BankBook::getUrl() => 'Bank Book', '' => 'Import bank statement'];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(2)->schema([
                Select::make('ledger_id')->label('Bank account')->required()->placeholder('Choose the bank account')
                    ->options(fn () => BankStatementService::accounts()->pluck('name', 'id'))
                    ->helperText('Not in the list? Add it under Ledgers, in the group Bank Accounts.'),
                FileUpload::make('file')->label('Statement PDF')->required()->disk('local')->directory('tmp-uploads')
                    ->storeFileNamesIn('file_name')->acceptedFileTypes(['application/pdf'])
                    ->helperText('The PDF your bank gives, of any bank. It can be password protected.')
                    ->maxSize((int) config('billing.import_max_kb')),
            ]),
        ]);
    }

    public function check(BankStatementService $service): void
    {
        $state = $this->getSchema('form')?->getState() ?? [];
        $path = TmpUpload::path($state['file'] ?? null);
        $this->reset('statementId', 'password', 'passwordError');
        try {
            $bank = Ledger::query()->findOrFail((int) $state['ledger_id']);
            $this->statementId = $service->start(Records::company(), $bank, $path, (string) ($state['file_name'] ?? 'statement.pdf'))->id;
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
        $this->data['file'] = null;
        $this->data['file_name'] = null;
    }

    public function openWithPassword(BankStatementService $service): void
    {
        $statement = $this->statement();
        $password = $this->password;
        $this->password = '';
        $this->passwordError = '';
        if ($statement === null) {
            return;
        }
        if (trim($password) === '') {
            $this->passwordError = 'Enter the password of this PDF.';

            return;
        }
        try {
            $service->unlock(Records::company(), $statement, $password);
        } catch (DomainException $e) {
            if ($e->errorCode === 'PDF_PASSWORD_WRONG') {
                $this->passwordError = $e->getMessage();

                return;
            }
            $this->statementId = null;
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
    }

    /** Ledger typed or picked for an entry; empty clears it. */
    public function setLedger(int $lineId, string $name, BankStatementService $service): void
    {
        $name = trim($name);
        $ledger = $name === '' ? null : Ledger::query()->where('name', $name)->first();
        if ($name !== '' && $ledger === null) {
            Notification::make()->danger()->title('There is no ledger named "'.$name.'". Pick one from the list.')->send();

            return;
        }
        $this->changeLine($lineId, ['counter_ledger_id' => $ledger?->id], $service);
    }

    /** Entries that are no longer shown must not stay picked. */
    public function updatedSearch(): void
    {
        $this->picked = [];
    }

    public function assignHead(BankStatementService $service): void
    {
        $statement = $this->statement() ?? abort(404);
        $name = trim($this->head);
        $ledger = Ledger::query()->where('name', $name)->first();
        if ($ledger === null) {
            Notification::make()->danger()->title($name === '' ? 'Choose the ledger first.' : 'There is no ledger named "'.$name.'". Pick one from the list.')->send();

            return;
        }
        /** @var User|null $user */
        $user = Auth::user();
        try {
            $r = $service->assign(Records::company(), $statement, $this->pickedIds(), $ledger->id, $user);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }
        $this->reset('picked', 'head');
        $body = trim(($r['skipped'] > 0 ? $r['skipped'].' left out, because they will not be saved. ' : '').($r['failed'] > 0 ? $r['failed'].' could not be changed; the reason is shown on each.' : ''));
        $note = Notification::make()->title($r['changed'].' '.($r['changed'] === 1 ? 'entry' : 'entries').' moved to '.$ledger->name.'.')->body($body !== '' ? $body : null);
        ($r['failed'] > 0 ? $note->warning()->persistent() : $note->success())->send();
    }

    /** Whether Save takes the picked entries. */
    public function choosePicked(bool $save, BankStatementService $service): void
    {
        $service->choose($this->statement() ?? abort(404), $this->pickedIds(), $save);
        $this->reset('picked');
    }

    /** @return list<int> */
    private function pickedIds(): array
    {
        return array_values(array_map(intval(...), $this->picked));
    }

    /** @param array{counter_ledger_id?: int|null, selected?: bool} $change */
    private function changeLine(int $lineId, array $change, BankStatementService $service): void
    {
        $line = BankStatementLine::query()->where('statement_id', $this->statementId)->findOrFail($lineId);
        try {
            $service->change($line, $change);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    public function importNow(BankStatementService $service): void
    {
        $statement = $this->statement() ?? abort(404);
        /** @var User|null $user */
        $user = Auth::user();
        try {
            $r = $service->import(Records::company(), $statement, $user);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $title = 'Saved '.$r['imported'].' '.($r['imported'] === 1 ? 'entry' : 'entries').' in the Bank Book.';
        $body = trim(($r['suspense'] > 0 ? $r['suspense'].' without a ledger went to Suspense A/c. ' : '').($r['failed'] > 0 ? $r['failed'].' could not be saved; the reason is shown on each.' : ''));
        $note = Notification::make()->title($title)->body($body !== '' ? $body : null);
        ($r['failed'] > 0 ? $note->warning()->persistent() : $note->success())->send();
    }

    public function discard(BankStatementService $service): void
    {
        $statement = $this->statement();
        if ($statement !== null) {
            try {
                $service->discard($statement);
            } catch (DomainException $e) {
                Notification::make()->danger()->title($e->getMessage())->send();

                return;
            }
        }
        $this->reset('statementId', 'password', 'passwordError');
    }

    public function open(int $id): void
    {
        $this->reset('password', 'passwordError', 'search', 'picked', 'head');
        $this->statementId = BankStatement::query()->findOrFail($id)->id;
    }

    public function close(): void
    {
        $this->reset('statementId', 'password', 'passwordError', 'search', 'picked', 'head');
    }

    public function statement(): ?BankStatement
    {
        return $this->statementId === null ? null : BankStatement::query()->with('ledger')->find($this->statementId);
    }

    /** @return Collection<int, BankStatementLine> */
    public function lines(BankStatement $statement): Collection
    {
        return $statement->lines()->with(['counterLedger', 'voucher'])->get();
    }

    /**
     * Entries that have every word of the search in their text, number, date, amount or ledger.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @return Collection<int, BankStatementLine>
     */
    public function found(Collection $lines): Collection
    {
        $words = preg_split('/\s+/', mb_strtolower(trim($this->search)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return $lines;
        }

        return $lines->filter(function (BankStatementLine $l) use ($words): bool {
            $text = mb_strtolower(implode(' ', [
                $l->narration, $l->reference, $l->date->format('d-m-Y'), $l->amount(), Money::format($l->amount()),
                $l->counterLedger->name ?? 'Suspense A/c', $l->voucher?->voucher_number,
            ]));

            foreach ($words as $word) {
                if (! str_contains($text, $word)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /** @param Collection<int, BankStatementLine> $lines @return array{withdrawal: string, deposit: string, ready: int, blank: int, in_books: int, unproved: int} */
    public function figures(Collection $lines): array
    {
        $ready = $lines->filter(fn (BankStatementLine $l): bool => $l->selected && $l->status !== BankStatementLine::IMPORTED);

        return [
            'withdrawal' => Money::str(Money::sum($lines->pluck('withdrawal'))), 'deposit' => Money::str(Money::sum($lines->pluck('deposit'))),
            'ready' => $ready->count(), 'blank' => $ready->whereNull('counter_ledger_id')->count(),
            'in_books' => $lines->whereIn('status', [BankStatementLine::MATCHED, BankStatementLine::DUPLICATE])->count(),
            'unproved' => $lines->filter(fn (BankStatementLine $l): bool => $l->balance_ok === false)->count(),
        ];
    }

    /** @return list<string> */
    public function ledgerNames(BankStatement $statement): array
    {
        return array_values(Ledger::query()->where('is_active', true)->whereKeyNot($statement->ledger_id)->orderBy('name')->pluck('name')->all());
    }

    /** @return Collection<int, BankStatement> */
    public function earlier(): Collection
    {
        return BankStatement::query()->with('ledger')->withCount(['lines', 'lines as saved_count' => fn ($q) => $q->where('status', BankStatementLine::IMPORTED)])->latest('id')->limit(20)->get();
    }

    public function voucherUrl(BankStatementLine $line): ?string
    {
        return $line->voucher !== null ? VoucherLinks::edit($line->voucher) : null;
    }
}
