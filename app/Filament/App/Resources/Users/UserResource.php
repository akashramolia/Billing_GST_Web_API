<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Users;

use App\Actions\Account\TeamActions;
use App\Domain\Access\Permissions;
use App\Domain\Exceptions\DomainException;
use App\Filament\App\Support\HistoryAction;
use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Http\Controllers\Api\V1\AuthController;
use App\Models\AccountRole;
use App\Models\User;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** The owner adds people to their account and gives each a role (module 30, T-201). */
class UserResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = User::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'Users';

    protected static ?int $navigationSort = 9;

    protected static ?string $modelLabel = 'user';

    protected static ?string $slug = 'users';

    public static function roleArea(): string
    {
        return Permissions::OWNER;
    }

    public static function owner(): User
    {
        return Records::as(auth()->user(), User::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('account_id', self::owner()->account_id ?? 0)->whereNull('removed_at')->with(['role', 'assignedCompanies']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            Select::make('account_role_id')->label('Role')->required()->native(false)
                ->options(fn (): array => AccountRole::query()->where('account_id', self::owner()->account_id)->orderBy('name')->pluck('name', 'id')->all())
                ->helperText('What each role may do is set under Roles.'),
            CheckboxList::make('company_ids')->label('Companies')->columnSpanFull()->columns(2)->bulkToggleable()
                ->options(fn (): array => self::owner()->accessibleCompanies()->orderBy('name')->pluck('name', 'id')->all())
                ->required()->validationMessages(['required' => 'Choose at least one company for this user.'])
                ->helperText('They can open only the companies ticked here. A company you create later has to be ticked for them too.'),
            TextInput::make('email')->email()->required()->maxLength(150)->unique(ignoreRecord: true)->disabledOn('edit')
                ->validationMessages(['unique' => 'This email already has a login. Use another email.'])
                ->helperText('They log in with this email, on the web and in the app.'),
            TextInput::make('mobile')->tel()->regex('/^[6-9]\d{9}$/')->maxLength(10)->unique('users', 'mobile', ignoreRecord: true)
                ->validationMessages(['regex' => AuthController::MOBILE_MESSAGES['mobile.regex'], 'unique' => AuthController::MOBILE_MESSAGES['mobile.unique']]),
            TextInput::make('password')->password()->revealable()->minLength(8)->visibleOn('create')
                ->helperText('Leave empty to email them a link to set their own password.'),
            Toggle::make('is_active')->label('Can log in')->visibleOn('edit')->helperText('Turn off to log them out everywhere.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $other = fn (User $record): bool => ! $record->isOwner();

        return $table->defaultSort(fn (Builder $query) => $query->orderByDesc('is_owner')->orderBy('name'))
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('email')->searchable()->summarize(Totals::count('Users')),
                TextColumn::make('mobile')->placeholder('—'),
                TextColumn::make('role_name')->label('Role')->badge()->color(fn (User $record): string => $record->isOwner() ? 'success' : 'primary')
                    ->state(fn (User $record): string => $record->isOwner() ? 'Owner' : $record->role->name ?? '—'),
                TextColumn::make('company_names')->label('Companies')->wrap()
                    ->state(fn (User $record): string => $record->isOwner() ? 'All companies' : ($record->assignedCompanies->pluck('name')->implode(', ') ?: 'None')),
                IconColumn::make('is_active')->label('Can log in')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->visible($other)
                    ->mutateRecordDataUsing(fn (array $data, User $record): array => ['company_ids' => $record->assignedCompanies->pluck('id')->all()] + $data)
                    ->action(fn (User $record, array $data, EditAction $action) => self::attempt(fn () => app(TeamActions::class)->updateUser(self::owner(), $record, $data), 'User saved', $action)),
                ActionGroup::make([
                    Action::make('passwordLink')->label('Send password link')->icon(Heroicon::OutlinedEnvelope)
                        ->visible(fn (User $record): bool => $other($record) && $record->isActiveMember())
                        ->requiresConfirmation()->modalDescription(fn (User $record): string => 'We will email '.$record->email.' a link to set a new password.')
                        ->action(fn (User $record) => self::attempt(fn () => app(TeamActions::class)->sendPasswordLink(self::owner(), $record), 'Link sent to '.$record->email)),
                    HistoryAction::make(),
                    Action::make('remove')->label('Remove user')->icon(Heroicon::OutlinedTrash)->color('danger')->visible($other)
                        ->requiresConfirmation()->modalHeading(fn (User $record): string => 'Remove '.$record->name.'?')
                        ->modalDescription('They are logged out and can no longer log in to your account. Bills and entries they made stay, with their name in History.')
                        ->modalSubmitActionLabel('Remove')
                        ->action(fn (User $record) => self::attempt(fn () => app(TeamActions::class)->removeUser(self::owner(), $record), 'User removed')),
                ]),
            ]);
    }

    /** Runs a change and tells its result; on a refusal an open form stays open. */
    public static function attempt(Closure $change, string $done, ?Action $action = null): void
    {
        try {
            $change();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            $action?->halt();

            return;
        }
        Notification::make()->success()->title($done)->send();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageUsers::route('/')];
    }
}
