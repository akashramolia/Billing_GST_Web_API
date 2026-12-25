<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\GroupAdmins;

use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Models\Plan;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Group admins (T-04A): only the platform (super) admin sees and manages them. */
class GroupAdminResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $navigationLabel = 'Group admins';

    protected static ?string $modelLabel = 'group admin';

    protected static ?string $slug = 'group-admins';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u instanceof User && $u->isSuperAdmin();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('admin_role', User::ROLE_GROUP)->withCount('managedAccounts');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            TextInput::make('email')->email()->required()->maxLength(150)->unique(ignoreRecord: true)->disabledOn('edit'),
            TextInput::make('mobile')->tel()->regex('/^[6-9]\d{9}$/')->maxLength(10)->unique('users', 'mobile', ignoreRecord: true)
                ->validationMessages(['unique' => 'This mobile number is already registered.']),
            Select::make('admin_plan_id')->label('Plan')->native(false)
                ->required(fn (?User $record): bool => $record?->admin_plan_id !== null || $record === null)
                ->selectablePlaceholder(fn (?User $record): bool => $record !== null && $record->admin_plan_id === null)
                ->placeholder('No plan: their new subscribers start on Basic')
                ->options(fn (?User $record): array => Plan::options(Plan::GROUP_ADMIN, $record?->admin_plan_id))
                ->default(fn (): ?int => array_key_first(Plan::options(Plan::GROUP_ADMIN)))
                ->helperText('How many subscribers they may have, and what each of those can use. A new plan also goes to their subscribers, except those with a plan of their own.'),
            TextInput::make('password')->password()->revealable()->minLength(8)->visibleOn('create')
                ->helperText('Leave empty to email them a link to set their own password.'),
            Toggle::make('is_active')->label('Active')->default(true)->visibleOn('edit')
                ->helperText('Inactive group admins cannot log in.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->summarize(Totals::count('Group admins')),
                TextColumn::make('mobile')->toggleable(),
                TextColumn::make('adminPlan.name')->label('Plan')->placeholder('—'),
                TextColumn::make('managed_accounts_count')->label('Subscribers')->sortable(),
                TextColumn::make('last_login_at')->label('Last login')->dateTime('d-m-Y H:i')->placeholder('—'),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->using(fn (Model $record, array $data) => app(SubscriberAdmin::class)
                    ->updateGroupAdmin(Records::as(auth()->user(), User::class), Records::as($record, User::class), $data)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageGroupAdmins::route('/')];
    }
}
