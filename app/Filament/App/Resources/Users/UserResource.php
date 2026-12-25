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
use App\Models\AccountMember;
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

    protected static ?string $model = AccountMember::class;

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
        return parent::getEloquentQuery()->where('account_id', self::owner()->account_id ?? 0)->with(['user', 'role', 'companies']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            Select::make('account_role_id')->label('Role')->required()->native(false)
                ->options(fn (): array => AccountRole::query()->where('account_id', self::owner()->account_id)->orderBy('name')->pluck('name', 'id')->all())
                ->helperText('What each role may do is set under Roles.'),
            CheckboxList::make('company_ids')->label('Companies')->columnSpanFull()->columns(2)->bulkToggleable()
                ->options(fn (): array => self::owner()->account?->companies()->orderBy('name')->pluck('name', 'id')->all() ?? [])
                ->required()->validationMessages(['required' => 'Choose at least one company for this user.'])
                ->helperText('They can open only the companies ticked here. A company you create later has to be ticked for them too.'),
            TextInput::make('email')->email()->required()->maxLength(150)->disabledOn('edit')
                ->helperText(fn (string $operation): string => $operation === 'edit' ? 'They log in with this email, on the web and in the app.'
                    : 'We email them a login ID and password. If they already use Aristo, they keep their login and get an email that you added them.'),
            TextInput::make('mobile')->label('Mobile number')->tel()->required()->regex('/^[6-9]\d{9}$/')->maxLength(10)
                ->validationMessages(['regex' => AuthController::MOBILE_MESSAGES['mobile.regex']]),
            Toggle::make('is_active')->label('Has access')->visibleOn('edit')->helperText('Turn off to stop them opening your companies.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->emptyStateHeading('No users yet')->emptyStateDescription('You, the owner, open every company. Add the people who work with you.')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('user.email')->label('Email')->searchable()->summarize(Totals::count('Users')),
                TextColumn::make('mobile')->placeholder('—'),
                TextColumn::make('role.name')->label('Role')->badge()->placeholder('—'),
                TextColumn::make('company_names')->label('Companies')->wrap()
                    ->state(fn (AccountMember $record): string => $record->companies->pluck('name')->implode(', ') ?: 'None'),
                IconColumn::make('is_active')->label('Has access')->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, AccountMember $record): array => ['company_ids' => $record->companies->pluck('id')->all(), 'email' => $record->user?->email] + $data)
                    ->action(fn (AccountMember $record, array $data, EditAction $action) => self::attempt(fn () => app(TeamActions::class)->updateUser(self::owner(), $record, $data), 'User saved', $action)),
                ActionGroup::make([
                    Action::make('passwordLink')->label('Send password link')->icon(Heroicon::OutlinedEnvelope)
                        ->visible(fn (AccountMember $record): bool => $record->is_active)
                        ->requiresConfirmation()->modalDescription(fn (AccountMember $record): string => 'We will email '.$record->user?->email.' a link to set a new password.')
                        ->action(fn (AccountMember $record) => self::attempt(fn () => app(TeamActions::class)->sendPasswordLink(self::owner(), $record), 'Link sent to '.$record->user?->email)),
                    HistoryAction::make(),
                    Action::make('remove')->label('Remove user')->icon(Heroicon::OutlinedTrash)->color('danger')
                        ->requiresConfirmation()->modalHeading(fn (AccountMember $record): string => 'Remove '.$record->name.'?')
                        ->modalDescription('They can no longer open your companies. Bills and entries they made stay, with their name in History.')
                        ->modalSubmitActionLabel('Remove')
                        ->action(fn (AccountMember $record) => self::attempt(fn () => app(TeamActions::class)->removeUser(self::owner(), $record), 'User removed')),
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
