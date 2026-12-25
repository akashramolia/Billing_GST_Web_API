<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Plans;

use App\Domain\Saas\Features;
use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Support\Totals;
use App\Models\Plan;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** What each plan costs and includes (module 32). A change works at once for every subscriber on the plan. */
class PlanResource extends Resource
{
    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->required()->maxLength(30)->unique(ignoreRecord: true)->disabledOn('edit'),
            TextInput::make('name')->required()->maxLength(60),
            Select::make('audience')->label('Plan for')->required()->selectablePlaceholder(false)->live()->default(Plan::SUBSCRIBER)->disabledOn('edit')
                ->options([Plan::SUBSCRIBER => 'A business', Plan::GROUP_ADMIN => 'A group admin with several subscribers']),
            TextInput::make('limits.max_subscribers')->label('Subscribers they can manage')->integer()->minValue(1)->placeholder('No limit')
                ->visible(fn (Get $get): bool => $get('audience') === Plan::GROUP_ADMIN)
                ->dehydrateStateUsing(fn (mixed $state): ?int => blank($state) ? null : (int) $state),
            TextInput::make('price')->numeric()->minValue(0)->prefix('₹')->helperText('Leave empty for a free plan.'),
            Select::make('interval')->label('Price is for')->options(['year' => 'A year', 'month' => 'A month'])->requiredWith('price'),
            TextInput::make('limits.max_companies')->label(fn (Get $get): string => $get('audience') === Plan::GROUP_ADMIN ? 'Companies of each subscriber' : 'Companies')->integer()->minValue(1)->placeholder('No limit')
                ->dehydrateStateUsing(fn (mixed $state): ?int => blank($state) ? null : (int) $state),
            TextInput::make('limits.max_users')->label(fn (Get $get): string => $get('audience') === Plan::GROUP_ADMIN ? 'Users of each subscriber, with the owner' : 'Users, with the owner')->integer()->minValue(1)->placeholder('No limit')
                ->dehydrateStateUsing(fn (mixed $state): ?int => blank($state) ? null : (int) $state),
            CheckboxList::make('limits.features')->label('Features')->options(Features::ALL)->columns(2)->bulkToggleable()->columnSpanFull()
                ->helperText('Everything else (bills, vouchers, stock, GST reports, final accounts) is in every plan. Tally sync must also be turned on per subscriber.')
                ->afterStateHydrated(fn (CheckboxList $component, mixed $state) => $component->state(in_array('*', (array) $state, true) ? array_keys(Features::ALL) : (array) $state))
                // All ticked = "*", so a feature added later is in the plan as well.
                ->dehydrateStateUsing(fn (mixed $state): array => count((array) $state) === count(Features::ALL) ? ['*'] : array_values((array) $state)),
            TextInput::make('sort')->label('Order in the list')->integer()->default(0),
            Toggle::make('is_active')->label('Can be given to subscribers')->default(true)->helperText('Subscribers already on the plan keep it when this is off.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')
            ->columns([
                TextColumn::make('sort')->label('#'), TextColumn::make('name')->summarize(Totals::count('Plans')), TextColumn::make('price')->state(fn (Plan $record): string => $record->priceText()),
                TextColumn::make('audience')->label('For')->state(fn (Plan $record): string => ! $record->forGroupAdmins() ? 'A business' : 'Group admin, '.($record->limit('max_subscribers') === null ? 'any number of' : 'up to '.$record->limit('max_subscribers')).' subscribers')->wrap(),
                TextColumn::make('companies')->state(fn (Plan $record): string => (string) ($record->limit('max_companies') ?? 'No limit')),
                TextColumn::make('users')->state(fn (Plan $record): string => (string) ($record->limit('max_users') ?? 'No limit')),
                TextColumn::make('features')->wrap()->state(fn (Plan $record): string => $record->featureText()),
                TextColumn::make('accounts_count')->counts('accounts')->label('Subscribers'),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([EditAction::make()->after(fn (Plan $record) => app(SubscriberAdmin::class)->planEdited($record))]);
    }

    /** Platform (super) admin only; group admins don't see it (T-04A). */
    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u instanceof User && $u->isSuperAdmin();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManagePlans::route('/')];
    }
}
