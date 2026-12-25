<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Access\Access;
use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Exceptions\DomainException;
use App\Domain\TallySync\Connections;
use App\Domain\TallySync\Connector;
use App\Domain\TallySync\TallyNames;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Filament\App\Support\DateInput;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\TallyTask;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

/** Connects a Tally company and shows how the sync is doing (module 24). */
class TallySync extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'Tally sync';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Tally sync';

    protected static ?string $slug = 'tally-sync';

    protected string $view = 'filament.app.pages.tally-sync';

    /** The pairing code, shown once. */
    public ?string $code = null;

    public static function roleNeeds(): string
    {
        return 'tally_sync.use';
    }

    public static function canAccess(): bool
    {
        return Access::can(static::roleNeeds()) && app(Connections::class)->allowed(Records::company());
    }

    public function getSubheading(): string
    {
        return 'Entries made in Tally come to Aristo, and bills made in Aristo go to Tally.';
    }

    private function connection(): TallyConnection
    {
        return app(Connections::class)->for(Records::company());
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $c = $this->connection();
        if ($c->pair_code_hash === null || $c->pair_code_expires_at?->isPast()) {
            $this->code = null;
        }

        return [
            'c' => $c,
            'download' => is_file(public_path(config('billing.tally_connector_file'))) ? asset(config('billing.tally_connector_file')) : null,
            'reading' => $c->status === TallyConnection::READING ? $this->reading($c) : null,
            'found' => $c->status === TallyConnection::REVIEW ? $this->found($c) : null,
            'counts' => $c->isStarted() ? $this->counts($c) : null,
        ];
    }

    /** @return array{done: int, total: int, failed: bool} */
    private function reading(TallyConnection $c): array
    {
        $all = $c->tasks()->where('op', TallyTask::EXPORT)->toBase()->pluck('status');

        return ['done' => $all->filter(fn ($s) => $s === TallyTask::DONE)->count(), 'total' => $all->count(), 'failed' => $all->contains(TallyTask::FAILED)];
    }

    /**
     * What the first read found, for the check before the start.
     *
     * @return array{masters: list<array{0: string, 1: int}>, tally: list<array{0: string, 1: int, 2: string}>, ours: list<array{0: string, 1: int, 2: string}>}
     */
    private function found(TallyConnection $c): array
    {
        $names = new TallyNames($c);
        $byKind = [];
        foreach ($c->links()->where('kind', TallyLink::VOUCHER)->where('origin', TallyLink::FROM_TALLY)->groupBy('type')
            ->toBase()->selectRaw('type, count(*) as n, coalesce(sum(amount), 0) as total')->get() as $row) {
            $label = $names->voucherKind((string) $row->type) !== null ? $row->type : $row->type.' (not brought in)';
            $byKind[] = [(string) $label, (int) $row->n, (string) $row->total];
        }
        $ours = [];
        foreach (Connector::unsent($c)->toBase()->groupBy('voucher_type')->selectRaw('voucher_type, count(*) as n, coalesce(sum(grand_total), 0) as total')->get() as $row) {
            $ours[] = [VoucherType::from($row->voucher_type)->label(), (int) $row->n, (string) $row->total];
        }

        return [
            'masters' => [
                ['Ledgers (customers, suppliers and others)', $c->links()->where('kind', TallyLink::LEDGER)->count()],
                ['Stock items', $c->links()->where('kind', TallyLink::ITEM)->count()],
            ],
            'tally' => $byKind,
            'ours' => $ours,
        ];
    }

    /** @return array{attention: int, incoming: int, outgoing: int, from_tally: int, from_aristo: int} */
    private function counts(TallyConnection $c): array
    {
        $n = fn (Closure $q): int => $c->links()->where($q)->count();

        return [
            'attention' => $n(fn ($q) => $q->where('state', TallyLink::ATTENTION)),
            'incoming' => $n(fn ($q) => $q->where('state', TallyLink::INCOMING)),
            'outgoing' => $n(fn ($q) => $q->whereIn('state', [TallyLink::OUTGOING, TallyLink::SENT])),
            'from_tally' => $n(fn ($q) => $q->where('kind', TallyLink::VOUCHER)->where('state', TallyLink::SYNCED)->where('origin', TallyLink::FROM_TALLY)),
            'from_aristo' => $n(fn ($q) => $q->where('kind', TallyLink::VOUCHER)->where('state', TallyLink::SYNCED)->where('origin', TallyLink::FROM_ARISTO)),
        ];
    }

    // ---------------------------------------------------------------- buttons

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncNow')->label('Sync now')->icon(Heroicon::OutlinedArrowPath)
                ->visible(fn () => $this->connection()->status === TallyConnection::ACTIVE)
                ->action(function (): void {
                    app(Connections::class)->syncNow($this->connection());
                    Notification::make()->success()->title('Sync asked for')->body('It starts within a minute if the connector is running and Tally is open.')->send();
                }),
            Action::make('resume')->label('Resume')->icon(Heroicon::OutlinedPlay)
                ->visible(fn () => $this->connection()->status === TallyConnection::PAUSED)
                ->action(fn () => $this->attempt(fn (Connections $s) => $s->resume($this->connection()), 'Sync resumed')),
            ActionGroup::make([
                Action::make('pause')->label('Pause')->icon(Heroicon::OutlinedPause)
                    ->visible(fn () => $this->connection()->status === TallyConnection::ACTIVE)
                    ->action(fn () => $this->attempt(fn (Connections $s) => $s->pause($this->connection()), 'Sync paused')),
                Action::make('newPc')->label('Connect another PC')->icon(Heroicon::OutlinedComputerDesktop)
                    ->visible(fn () => $this->connection()->isStarted())
                    ->requiresConfirmation()->modalDescription('You get a new code for the connector on the other PC. The connector on the present PC stops once the code is used.')
                    ->action(fn () => $this->attempt(fn (Connections $s) => $this->code = $s->newCode(Records::company(), Records::as(auth()->user(), User::class)))),
                Action::make('disconnect')->label('Disconnect')->icon(Heroicon::OutlinedXCircle)->color('danger')
                    ->requiresConfirmation()->modalHeading('Disconnect Tally?')
                    ->modalDescription('The sync stops. Everything already in Aristo and in Tally stays, and entries that came from Tally can be edited here again.')
                    ->action(fn () => $this->attempt(fn (Connections $s) => $s->disconnect($this->connection()), 'Tally disconnected')),
            ])->visible(fn () => $this->connection()->isConnected()),
        ];
    }

    public function codeAction(): Action
    {
        return Action::make('code')->label(fn () => $this->code === null ? 'Get a code' : 'Get a new code')
            ->action(fn () => $this->attempt(fn (Connections $s) => $this->code = $s->newCode(Records::company(), Records::as(auth()->user(), User::class))));
    }

    public function chooseAction(): Action
    {
        return Action::make('choose')->label('Choose the Tally company')
            ->modalHeading('Which Tally company belongs to '.Records::company()->name.'?')
            ->modalSubmitActionLabel('Read Tally')
            ->disabled(fn () => ($this->connection()->open_companies ?? []) === [])
            ->fillForm(function (): array {
                $open = $this->connection()->open_companies ?? [];
                $books = CarbonImmutable::parse(Records::company()->books_begin_date);

                return ['guid' => count($open) === 1 ? $open[0]['guid'] : null, 'sync_from' => CompanyProvisioner::fyStart(CarbonImmutable::now())->max($books)->toDateString()];
            })
            ->schema([
                Select::make('guid')->label('Company open in Tally')->required()
                    ->options(fn () => collect($this->connection()->open_companies ?? [])->pluck('name', 'guid')->all()),
                DateInput::make('sync_from')->label('Sync entries from')->required()
                    ->helperText('Older entries stay where they are. Usually the first day of the financial year.'),
            ])
            ->action(fn (array $data) => $this->attempt(fn (Connections $s) => $s->choose($this->connection(), $data['guid'], $data['sync_from'])));
    }

    public function readAgainAction(): Action
    {
        return Action::make('readAgain')->label('Start over')->color('gray')
            ->action(fn () => $this->attempt(fn (Connections $s) => $s->readAgain($this->connection())));
    }

    public function startAction(): Action
    {
        $names = fn () => TallyLink::query()->where('kind', TallyLink::LEDGER)->where('connection_id', $this->connection()->id)->orderBy('name')->pluck('name', 'name')->all();

        return Action::make('start')->label('Start sync')
            ->modalHeading('Start the sync')->modalSubmitActionLabel('Start sync')
            ->fillForm(fn () => ['send_existing' => true, 'own_types' => '1', 'ledgers' => app(Connections::class)->suggestedLedgers($this->connection())])
            ->schema([
                Toggle::make('send_existing')->label('Also send the bills already made in Aristo to Tally')
                    ->helperText('Bills from '.$this->connection()->sync_from?->format('d-m-Y').' on. New bills always go.'),
                Radio::make('own_types')->label('Bills from Aristo are saved in Tally under')->required()->options(['1' => 'Their own voucher types ("Aristo Sales", "Aristo Receipt" …)', '0' => 'Tally\'s usual types ("Sales", "Receipt" …)'])
                    ->descriptions(['1' => 'Recommended. Bill numbers stay the same in both.', '0' => 'Only if numbering in Tally is set to manual, otherwise Tally gives the bills other numbers.']),
                Section::make('Ledgers in Tally')->description('Which ledger in Tally each of these is. Leave empty to make a new one.')->collapsible()->columns(2)
                    ->schema(array_map(fn (string $key) => Select::make('ledgers.'.$key)->label(SystemLedger::from($key)->defaultName())->options($names)->searchable()->placeholder('Make a new ledger'), Connections::LEDGERS)),
            ])
            ->action(fn (array $data) => $this->attempt(fn (Connections $s) => $s->start($this->connection(), $data['own_types'] === '1', (bool) $data['send_existing'], $data['ledgers'] ?? []), 'Sync started'));
    }

    private function attempt(Closure $do, ?string $done = null): void
    {
        try {
            $do(app(Connections::class));
            if ($done !== null) {
                Notification::make()->success()->title($done)->send();
            }
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        }
        $this->resetTable();
    }

    // ---------------------------------------------------------------- entries

    public function table(Table $table): Table
    {
        $states = [
            TallyLink::ATTENTION => 'Needs attention', TallyLink::SYNCED => 'In both', TallyLink::INCOMING => 'Coming from Tally',
            TallyLink::OUTGOING => 'Going to Tally', TallyLink::SENT => 'Going to Tally', TallyLink::SKIPPED => 'Left out',
        ];

        return $table->heading('Entries')->modelLabel('entry')->pluralModelLabel('entries')
            ->query(fn () => TallyLink::query()->where('connection_id', $this->connection()->id)
                ->where(fn (Builder $q) => $q->where('kind', TallyLink::VOUCHER)->orWhere('state', TallyLink::ATTENTION)))
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->date('d-m-Y')->placeholder('—')->sortable(),
                TextColumn::make('name')->label('No. / name')->searchable()->summarize(Totals::count('Entries'))
                    ->url(fn (TallyLink $r) => $this->voucherUrl($r)),
                TextColumn::make('type')->label('Type')->state(fn (TallyLink $r) => match ($r->kind) {
                    TallyLink::LEDGER => 'Ledger', TallyLink::ITEM => 'Item', default => $r->type
                })->toggleable(),
                TextColumn::make('origin')->label('Made in')->formatStateUsing(fn (string $state) => $state === TallyLink::FROM_TALLY ? 'Tally' : 'Aristo'),
                TextColumn::make('state')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => $states[$state] ?? $state)
                    ->color(fn (string $state) => [TallyLink::ATTENTION => 'warning', TallyLink::SYNCED => 'success'][$state] ?? 'gray'),
                TextColumn::make('message')->label('What to know')->wrap()->placeholder(''),
                TextColumn::make('amount')->alignEnd()->weight('bold')->formatStateUsing(fn ($state) => Money::format((string) $state))
                    ->summarize(Totals::money()->query(fn ($query) => $query->where('kind', TallyLink::VOUCHER))),
            ])
            ->filters([
                SelectFilter::make('state')->label('Status')->options(array_diff_key($states, [TallyLink::SENT => 1]))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $s) => $q->whereIn('state', $s === TallyLink::OUTGOING ? [$s, TallyLink::SENT] : [$s])))
                    ->default(fn () => TallyLink::query()->where('state', TallyLink::ATTENTION)->exists() ? TallyLink::ATTENTION : null),
                SelectFilter::make('origin')->label('Made in')->options([TallyLink::FROM_TALLY => 'Tally', TallyLink::FROM_ARISTO => 'Aristo']),
            ])
            ->recordActions([ActionGroup::make(array_map(fn (string $a) => $this->entryAction($a), ['right', 'tally', 'send', 'retry', 'delete', 'cancel', 'leave']))
                ->label('Choose')->button()->size('sm')->color('gray')])
            ->toolbarActions([
                BulkAction::make('retryAll')->label('Try again')->icon(Heroicon::OutlinedArrowPath)->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $this->many($records, ['retry', 'send'])),
                BulkAction::make('leaveAll')->label('Leave out')->icon(Heroicon::OutlinedNoSymbol)->color('gray')->requiresConfirmation()->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $this->many($records, ['leave'])),
            ])
            ->emptyStateHeading('Nothing here')->emptyStateDescription('Entries show up as they are synced. Entries that need you are listed first.');
    }

    private function entryAction(string $action): Action
    {
        return Action::make('entry_'.$action)
            ->label(fn (TallyLink $record) => Connections::actions($record)[$action] ?? '')
            ->visible(fn (TallyLink $record) => isset(Connections::actions($record)[$action]))
            ->color(in_array($action, ['delete', 'cancel'], true) ? 'danger' : 'gray')
            ->requiresConfirmation(in_array($action, ['delete', 'cancel', 'tally'], true))
            ->modalDescription(['delete' => 'The entry is deleted in Aristo. A copy stays in the audit log. This cannot be undone.', 'cancel' => 'The entry is marked as cancelled in Tally.',
                'tally' => 'The entry in Aristo takes the figures from Tally and is edited in Tally from now on.'][$action] ?? null)
            ->action(fn (TallyLink $record) => $this->attempt(function (Connections $s) use ($record, $action): void {
                $s->act($this->connection(), $record, $action);
                $still = TallyLink::query()->find($record->id);
                if ($still?->state === TallyLink::ATTENTION) {
                    throw new DomainException((string) $still->message);
                }
            }));
    }

    /**
     * The first of these actions that fits each entry. Entries that need another decision are left alone.
     *
     * @param  Collection<int, TallyLink>  $records
     * @param  list<string>  $actions
     */
    private function many(Collection $records, array $actions): void
    {
        $this->attempt(function (Connections $s) use ($records, $actions): void {
            $n = 0;
            foreach ($records as $link) {
                // Decisions like "changed on both sides" are taken one by one.
                $fits = in_array($link->reason, ['changed', 'same_number', 'deleted_there', 'deleted_here'], true) && $actions !== ['leave'] ? []
                    : array_intersect($actions, array_keys(Connections::actions($link)));
                if ($fits !== []) {
                    $s->act($this->connection(), $link, reset($fits));
                    $n++;
                }
            }
            Notification::make()->success()->title($n.' of '.$records->count().' entries done')->send();
        });
    }

    private function voucherUrl(TallyLink $link): ?string
    {
        $voucher = $link->kind === TallyLink::VOUCHER && $link->record_id !== null ? Voucher::query()->find($link->record_id) : null;

        return $voucher !== null ? VoucherLinks::edit($voucher) : null;
    }
}
