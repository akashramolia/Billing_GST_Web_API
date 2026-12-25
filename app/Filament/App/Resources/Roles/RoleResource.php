<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Roles;

use App\Actions\Account\TeamActions;
use App\Domain\Access\Permissions;
use App\Filament\App\Resources\Users\UserResource;
use App\Filament\App\Support\HistoryAction;
use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Totals;
use App\Models\AccountRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Roles of the owner's users: which screens and actions each allows (module 30, T-201). */
class RoleResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = AccountRole::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'Roles';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'role';

    protected static ?string $slug = 'roles';

    public static function roleArea(): string
    {
        return Permissions::OWNER;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('account_id', UserResource::owner()->account_id ?? 0)->withCount('users');
    }

    public static function form(Schema $schema): Schema
    {
        $groups = [];
        foreach (Permissions::AREAS as $key => $area) {
            $groups[$area['group']][] = CheckboxList::make('permissions.'.$key)->label($area['label'])->inlineLabel()
                ->options(array_intersect_key(Permissions::ACTIONS, array_flip($area['actions'])))->columns(['default' => 2, 'sm' => 4]);
        }

        return $schema->columns(1)->components([
            TextInput::make('name')->label('Role name')->required()->maxLength(60)->placeholder('For example: Shop counter'),
            ...array_map(fn (string $group, array $lists) => Section::make($group)->compact()->schema($lists), array_keys($groups), $groups),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Role')->weight('bold')->summarize(Totals::count('Roles')),
                TextColumn::make('allows')->label('May do')->wrap()->listWithLineBreaks()->limitList(4)->expandableLimitedList()
                    ->state(fn (AccountRole $record): array => $record->summary()),
                TextColumn::make('users_count')->label('Users')->alignEnd(),
            ])
            ->recordActions([
                EditAction::make()->modalWidth(Width::FiveExtraLarge)
                    ->action(fn (AccountRole $record, array $data, EditAction $action) => UserResource::attempt(fn () => app(TeamActions::class)->saveRole(UserResource::owner(), $data, $record), 'Role saved', $action)),
                ActionGroup::make([
                    HistoryAction::make(),
                    Action::make('deleteRole')->label('Delete role')->icon(Heroicon::OutlinedTrash)->color('danger')->requiresConfirmation()
                        ->modalHeading(fn (AccountRole $record): string => 'Delete the role '.$record->name.'?')
                        ->action(fn (AccountRole $record) => UserResource::attempt(fn () => app(TeamActions::class)->deleteRole(UserResource::owner(), $record), 'Role deleted')),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageRoles::route('/')];
    }
}
