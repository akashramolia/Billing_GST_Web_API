<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\VoucherSeries;

use App\Actions\Masters\VoucherSeriesActions;
use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Filament\App\Support\LimitedResource;
use App\Filament\App\Support\WorkingYear;
use App\Filament\Support\Totals;
use App\Models\FinancialYear;
use App\Models\VoucherSeries;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Settings → Invoice & voucher numbering (modules 03, 20; same as the app's Numbering screen). */
class VoucherSeriesResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = VoucherSeries::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'Invoice & voucher numbering';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'numbering series';

    protected static ?string $pluralModelLabel = 'invoice & voucher numbering';

    protected static ?string $slug = 'numbering';

    public static function roleArea(): string
    {
        return 'company';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columnSpanFull()->columns(2)->schema([
                Select::make('financial_year_id')->label('Financial year')->required()
                    ->options(fn () => FinancialYear::query()->orderByDesc('start_date')->pluck('label', 'id'))
                    ->default(fn () => self::currentYearId())
                    ->disabledOn('edit')->dehydrated(fn (string $operation) => $operation === 'create'),
                Select::make('voucher_type')->label('Voucher type')->required()
                    ->options(self::typeOptions())->default(VoucherType::Sales->value)
                    ->disabledOn('edit')->dehydrated(fn (string $operation) => $operation === 'create'),
                TextInput::make('name')->label('Series name')->placeholder('Default')->maxLength(50)
                    ->helperText('For example Default, Cash or Branch 2.'),
                Toggle::make('is_default')->label('Default series for this type')->inline(false)
                    ->helperText('New vouchers of this type use the default series.'),
                TextInput::make('prefix')->maxLength(20)->placeholder('INV/26-27/')->live(debounce: 400),
                TextInput::make('suffix')->maxLength(20)->live(debounce: 400),
                TextInput::make('next_number')->label('Next number')->integer()->minValue(1)->default(1)->required()->live(debounce: 400)
                    ->helperText('Can only move forward past numbers already used.'),
                TextInput::make('padding')->label('Digits')->integer()->minValue(1)->maxValue(8)->default(4)->required()->live(debounce: 400),
                TextEntry::make('preview')->label('Next invoice number will be')->columnSpanFull()->weight('bold')
                    ->state(fn ($get) => self::preview((string) $get('prefix'), (int) $get('next_number'), (int) $get('padding'), (string) $get('suffix'))),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('voucher_type')->defaultPaginationPageOption(25)
            ->description('Numbers are unique per company, financial year and series, and are given when a voucher is saved. A new financial year starts again from 1.')
            ->columns([
                TextColumn::make('voucher_type')->label('Voucher type')->formatStateUsing(fn (VoucherType $state) => $state->label())->sortable(),
                TextColumn::make('name')->label('Series')->searchable()->summarize(Totals::count()),
                TextColumn::make('financialYear.label')->label('Year'),
                TextColumn::make('preview')->label('Next number')->state(fn (VoucherSeries $record) => $record->preview())->fontFamily('mono'),
                TextColumn::make('vouchers_count')->counts('vouchers')->label('Used'),
                IconColumn::make('is_default')->label('Default')->boolean(),
            ])
            ->filters([
                SelectFilter::make('financial_year_id')->label('Financial year')
                    ->options(fn () => FinancialYear::query()->orderByDesc('start_date')->pluck('label', 'id'))
                    ->default(fn () => self::currentYearId()),
                SelectFilter::make('voucher_type')->label('Voucher type')->options(self::typeOptions()),
            ])
            ->recordActions([
                EditAction::make()->using(fn (VoucherSeries $record, array $data, Action $action) => self::run(
                    $action, fn () => app(VoucherSeriesActions::class)->update($record, $data),
                )),
            ]);
    }

    /** Runs a domain action from a modal, keeping the modal open with the error when a rule fails. */
    public static function run(Action $action, callable $callback): ?VoucherSeries
    {
        try {
            return $callback();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();

            return null;
        }
    }

    public static function preview(string $prefix, int $next, int $padding, string $suffix): string
    {
        return $prefix.str_pad((string) max(1, $next), max(1, min(8, $padding)), '0', STR_PAD_LEFT).$suffix;
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        $options = [];
        foreach (VoucherType::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }

    public static function currentYearId(): ?int
    {
        return WorkingYear::id();
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageVoucherSeries::route('/')];
    }
}
