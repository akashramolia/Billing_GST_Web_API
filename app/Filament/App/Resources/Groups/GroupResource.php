<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Groups;

use App\Domain\Access\Access;
use App\Enums\GroupNature;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Ledgers\LedgerResource;
use App\Filament\App\Support\LimitedResource;
use App\Filament\Support\Totals;
use App\Models\AccountGroup;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Account groups (module 04). */
class GroupResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = AccountGroup::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?string $navigationLabel = 'Accounting groups';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'account group';

    protected static ?string $slug = 'groups';

    public static function roleArea(): string
    {
        return 'ledgers';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(100),
                Select::make('parent_id')->label('Under group')->searchable()
                    ->options(fn (?AccountGroup $record) => AccountGroup::query()->when($record, fn ($q) => $q->whereKeyNot($record->id))->orderBy('name')->pluck('name', 'id'))
                    ->disabled(fn (?AccountGroup $record) => (bool) $record?->is_system)->live()
                    ->helperText('Leave empty to create a primary group.'),
                Select::make('nature')->options(collect(GroupNature::cases())->mapWithKeys(fn ($c) => [$c->value => ucfirst($c->value)]))
                    ->visible(fn ($get, ?AccountGroup $record) => ! $get('parent_id') && ! $record?->is_system),
                Toggle::make('affects_gross_profit')->label('Affects gross profit (trading account)')
                    ->visible(fn ($get, ?AccountGroup $record) => ! $get('parent_id') && ! $record?->is_system),
                Textarea::make('notes')->rows(2)->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('parent.name')->label('Under')->summarize(Totals::count('Groups')),
                TextColumn::make('nature')->badge(),
                IconColumn::make('is_system')->label('Default')->boolean(),
            ])
            ->recordActions([
                EditAction::make()->label(fn (): string => static::may('edit') ? 'Edit' : 'View')->authorize(fn (): bool => static::may('view')),
                ActionGroup::make([
                    Action::make('ledgers')->label('Ledgers in this group')->icon(Heroicon::OutlinedBookOpen)->visible(fn (): bool => LedgerResource::canAccess())
                        ->url(fn (AccountGroup $record) => static::ledgersUrl($record)),
                    Action::make('summary')->label('Group summary report')->icon(Heroicon::OutlinedChartBar)->visible(fn (): bool => Access::can('books.view'))
                        ->url(fn (AccountGroup $record) => Reports::link(['report' => 'group-summary', 'group_id' => $record->id])),
                    Action::make('subGroup')->label('Add sub-group')->icon(Heroicon::OutlinedPlus)->visible(fn (): bool => static::may('create'))
                        ->url(fn (AccountGroup $record) => static::getUrl('create', ['parent' => $record->id])),
                ]),
            ]);
    }

    /** Ledgers list filtered to this group (app: "View ledgers in this group"). */
    public static function ledgersUrl(AccountGroup $group): string
    {
        return LedgerResource::getUrl('index', ['filters' => ['group_id' => ['value' => $group->id]]]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGroups::route('/'),
            'create' => Pages\CreateGroup::route('/create'),
            'edit' => Pages\EditGroup::route('/{record}/edit'),
        ];
    }
}
