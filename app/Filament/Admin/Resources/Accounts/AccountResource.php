<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Accounts;

use App\Domain\Accounting\MonthLockService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Http\Controllers\Web\ImpersonationController;
use App\Models\Account;
use App\Models\AccountMember;
use App\Models\Company;
use App\Models\MonthLock;
use App\Models\Plan;
use App\Models\User;
use App\Models\Voucher;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** SaaS subscribers (module 02, T-043). */
class AccountResource extends Resource
{
    protected static ?string $model = Account::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?string $navigationLabel = 'Subscribers';

    protected static ?string $modelLabel = 'subscriber';

    protected static ?string $slug = 'subscribers';

    public static function getEloquentQuery(): Builder
    {
        // Group admins see only their own subscribers (T-04A); other ids 404.
        $q = parent::getEloquentQuery()->with(['plan', 'admin'])->withCount(['companies', 'users', 'members']);
        $me = self::me();
        if ($me === null || ! $me->isAdmin()) {
            $q->whereRaw('1 = 0');
        } elseif ($me->isGroupAdmin()) {
            $q->where('admin_id', $me->id);
        }

        return $q;
    }

    public static function me(): ?User
    {
        $u = auth()->user();

        return $u instanceof User ? $u : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('name'), TextEntry::make('email'), TextEntry::make('mobile'),
                TextEntry::make('plan.name')->label('Plan'), TextEntry::make('status')->badge(),
                TextEntry::make('created_at')->label('Signed up')->dateTime('d-m-Y H:i'),
                TextEntry::make('deletion_requested_at')->label('Deletion requested')->dateTime('d-m-Y H:i')->placeholder('—'),
                TextEntry::make('tally_sync')->label('Tally sync')->state(fn (Account $record) => $record->tally_sync ? 'On' : 'Off'),
                TextEntry::make('gst_lookup')->label('GST lookup')->state(fn (Account $record) => $record->gst_lookup ? 'On' : 'Off'),
                TextEntry::make('vouchers')->label('Vouchers (all companies)')
                    ->state(fn (Account $record) => Voucher::query()->whereIn('company_id', $record->companies()->pluck('id'))->count()),
            ]),
            Section::make('Owner')->schema([
                RepeatableEntry::make('users')->columns(4)->schema([
                    TextEntry::make('name'), TextEntry::make('email'),
                    TextEntry::make('email_verified_at')->label('Verified')->dateTime('d-m-Y')->placeholder('no'),
                    TextEntry::make('last_login_at')->label('Last login')->dateTime('d-m-Y H:i')->placeholder('—'),
                ]),
            ]),
            Section::make('Users')->visible(fn (Account $record): bool => $record->members()->exists())->schema([
                RepeatableEntry::make('members')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('name'), TextEntry::make('user.email')->label('Email'),
                    TextEntry::make('role.name')->label('Role')->placeholder('—'),
                    TextEntry::make('user.last_login_at')->label('Last login')->dateTime('d-m-Y H:i')->placeholder('—'),
                ]),
            ]),
            Section::make('Companies')->schema([
                RepeatableEntry::make('companies')->columns(4)->schema([
                    TextEntry::make('name'), TextEntry::make('gstin')->placeholder('—'),
                    TextEntry::make('state.name')->label('State'), TextEntry::make('created_at')->dateTime('d-m-Y'),
                ]),
            ]),
            Section::make('Locked months')->schema([
                TextEntry::make('month_locks')->hiddenLabel()->listWithLineBreaks()->placeholder('No month is locked')
                    ->state(fn (Account $record): array => array_values(self::lockedMonths($record))),
            ]),
        ]);
    }

    /**
     * Locked months of a subscriber's companies (T-227): lock id => "Company: December 2026".
     *
     * @return array<int, string>
     */
    private static function lockedMonths(Account $account): array
    {
        return MonthLockService::ofAccount($account)
            ->mapWithKeys(fn (MonthLock $l) => [$l->id => $l->company?->name.': '.$l->label()])->all();
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->summarize(Totals::count('Subscribers')),
                TextColumn::make('mobile')->searchable()->toggleable(),
                TextColumn::make('plan.name')->label('Plan'),
                TextColumn::make('admin.name')->label('Group admin')->placeholder('—')->visible(fn () => (bool) self::me()?->isSuperAdmin())->toggleable(),
                TextColumn::make('companies_count')->label('Companies')->sortable()
                    ->summarize(Totals::using(fn ($query) => (string) Company::query()->whereIn('account_id', $query->pluck('id'))->count(), 'Total')),
                TextColumn::make('users_count')->label('Users')->state(fn (Account $record): int => (int) $record->getAttribute('users_count') + (int) $record->getAttribute('members_count'))
                    ->summarize(Totals::using(fn ($query) => (string) (User::query()->whereNull('removed_at')->whereIn('account_id', $query->pluck('id'))->count() + AccountMember::query()->whereIn('account_id', $query->pluck('id'))->count()), 'Total')),
                TextColumn::make('status')->badge()->color(fn ($state) => $state === Account::STATUS_SUSPENDED ? 'danger' : 'success'),
                TextColumn::make('deletion_requested_at')->label('Deletion')->date('d-m-Y')->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label('Signed up')->date('d-m-Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('admin_id')->label('Group admin')->visible(fn () => (bool) self::me()?->isSuperAdmin())
                    ->options(fn () => User::query()->where('admin_role', User::ROLE_GROUP)->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('plan_id')->label('Plan')->options(fn () => Plan::query()->orderBy('sort')->pluck('name', 'id')->all()),
                SelectFilter::make('status')->options([Account::STATUS_ACTIVE => 'Active', Account::STATUS_SUSPENDED => 'Suspended']),
                TernaryFilter::make('deletion_requested_at')->label('Deletion requested')->nullable(),
            ])
            ->recordActions([
                ViewAction::make(),
                ...self::recordActionsList(),
            ]);
    }

    /**
     * Impersonate / suspend / reactivate, shared by the table and the view page.
     *
     * @return list<Action>
     */
    public static function recordActionsList(): array
    {
        return [
            Action::make('impersonate')->label('Impersonate')->color('warning')->icon('heroicon-o-arrow-right-end-on-rectangle')
                ->requiresConfirmation()
                ->modalDescription('You will be logged in to the subscriber panel as this subscriber\'s owner. Use "Stop impersonating" in the orange bar to come back.')
                ->visible(fn (Account $record) => ! $record->isSuspended() && $record->deletion_requested_at === null)
                ->action(function (Account $record) {
                    try {
                        ImpersonationController::start(Records::as(auth()->user(), User::class), $record, app(SubscriberAdmin::class));
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return null;
                    }

                    return redirect()->to(url('app'));
                }),
            Action::make('assignAdmin')->label('Assign group admin')->icon('heroicon-o-user-group')
                ->visible(fn () => (bool) self::me()?->isSuperAdmin())
                ->fillForm(fn (Account $record) => ['admin_id' => $record->admin_id])
                ->schema([Select::make('admin_id')->label('Group admin')->placeholder('None (platform admin only)')
                    ->options(fn () => User::query()->where('admin_role', User::ROLE_GROUP)->orderBy('name')->pluck('name', 'id')->all())])
                ->action(function (Account $record, array $data, Action $action): void {
                    try {
                        app(SubscriberAdmin::class)->assignAdmin(Records::as(auth()->user(), User::class), $record, isset($data['admin_id']) ? (int) $data['admin_id'] : null);
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                        $action->halt();
                    }
                }),
            Action::make('changePlan')->label('Change plan')->icon('heroicon-o-rectangle-stack')->color('gray')
                ->visible(fn () => (bool) self::me()?->isSuperAdmin())
                ->modalDescription('Works at once. Nothing the subscriber has entered is deleted; features outside the new plan disappear from their menu, and Tally is disconnected if the new plan has no Tally sync.')
                ->modalSubmitActionLabel('Change plan')
                ->fillForm(fn (Account $record) => ['plan_id' => $record->plan_id])
                ->schema(fn (): array => [Select::make('plan_id')->label('Plan')->required()->native(false)->selectablePlaceholder(false)
                    ->options(fn (Account $record) => Plan::options(null, $record->plan_id))])
                ->action(function (Account $record, array $data): void {
                    $plan = Plan::query()->findOrFail((int) $data['plan_id']);
                    app(SubscriberAdmin::class)->setPlan(Records::as(auth()->user(), User::class), $record, $plan);
                    Notification::make()->success()->title($record->name.' is now on '.$plan->name)->send();
                }),
            Action::make('tallySync')->label(fn (Account $record) => $record->tally_sync ? 'Turn off Tally sync' : 'Turn on Tally sync')
                ->icon('heroicon-o-arrow-path-rounded-square')->color('gray')
                ->visible(fn () => (bool) self::me()?->isSuperAdmin())
                ->requiresConfirmation()
                ->modalDescription(fn (Account $record) => $record->tally_sync
                    ? 'The sync stops and the connector is disconnected. Everything already in Aristo and in Tally stays.'
                    : 'This subscriber gets the "Tally sync" page under Tools and can connect Tally, if their plan includes it.')
                ->action(function (Account $record): void {
                    app(SubscriberAdmin::class)->setTallySync(Records::as(auth()->user(), User::class), $record, ! $record->tally_sync);
                    Notification::make()->success()->title('Tally sync turned '.($record->tally_sync ? 'on' : 'off'))->send();
                }),
            Action::make('gstLookup')->label(fn (Account $record) => $record->gst_lookup ? 'Turn off GST lookup' : 'Turn on GST lookup')
                ->icon('heroicon-o-magnifying-glass')->color('gray')
                ->visible(fn () => (bool) self::me()?->isSuperAdmin())
                ->requiresConfirmation()
                ->modalDescription(fn (Account $record) => $record->gst_lookup
                    ? 'The Fetch details button disappears from this subscriber\'s web forms and app.'
                    : 'This subscriber gets the Fetch details button back, as long as GST lookup is on for everyone.')
                ->action(function (Account $record): void {
                    app(SubscriberAdmin::class)->setGstLookup(Records::as(auth()->user(), User::class), $record, ! $record->gst_lookup);
                    Notification::make()->success()->title('GST lookup turned '.($record->gst_lookup ? 'on' : 'off'))->send();
                }),
            Action::make('unlockMonths')->label('Unlock month')->icon('heroicon-o-lock-open')->color('gray')
                ->visible(fn (Account $record, $livewire) => $livewire instanceof ViewRecord && self::lockedMonths($record) !== [])
                ->modalDescription('Bills and vouchers of the chosen months can be changed again.')->modalSubmitActionLabel('Unlock')
                ->schema([CheckboxList::make('locks')->label('Locked months')->required()->options(fn (Account $record) => self::lockedMonths($record))])
                ->action(function (Account $record, array $data): void {
                    $locks = MonthLockService::ofAccount($record)->whereIn('id', array_map('intval', $data['locks']));
                    foreach ($locks as $lock) {
                        app(MonthLockService::class)->unlockAsAdmin(Records::as(auth()->user(), User::class), $lock);
                    }
                    Notification::make()->success()->title($locks->count().' month(s) unlocked')->send();
                }),
            Action::make('suspend')->color('danger')->icon('heroicon-o-no-symbol')->requiresConfirmation()
                ->modalDescription('Users of this subscriber are signed out and cannot use the web panel or the app until reactivated.')
                ->schema([Textarea::make('reason')->maxLength(500)])
                ->visible(fn (Account $record) => ! $record->isSuspended())
                ->action(fn (Account $record, array $data) => app(SubscriberAdmin::class)->suspend(Records::as(auth()->user(), User::class), $record, $data['reason'] ?? null)),
            Action::make('reactivate')->color('success')->icon('heroicon-o-check-circle')->requiresConfirmation()
                ->visible(fn (Account $record) => $record->isSuspended())
                ->action(fn (Account $record) => app(SubscriberAdmin::class)->reactivate(Records::as(auth()->user(), User::class), $record)),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAccounts::route('/'),
            'view' => Pages\ViewAccount::route('/{record}'),
        ];
    }
}
