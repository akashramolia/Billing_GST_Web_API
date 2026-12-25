<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Products;

use App\Domain\Inventory\FifoStockService;
use App\Filament\App\Support\LimitedResource;
use App\Filament\App\Support\QuickCreate;
use App\Filament\Support\Totals;
use App\Models\GstRate;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use BackedEnum;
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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Product / service master (module 07). */
class ProductResource extends Resource
{
    use LimitedResource;

    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Masters';

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'name';

    public static function roleArea(): string
    {
        return 'products';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columnSpanFull()->columns(3)->schema([
                TextInput::make('name')->required()->maxLength(150)->columnSpan(2),
                Textarea::make('description')->rows(2)->maxLength(1000)->columnSpanFull()
                    ->helperText('Printed under the product name on invoices.'),
                Select::make('type')->options(['goods' => 'Goods', 'service' => 'Service'])->default('goods')->required()->live(),
                TextInput::make('code')->maxLength(40),
                TextInput::make('barcode')->maxLength(64),
                QuickCreate::category(Select::make('category_id')->label('Category'))->options(fn () => ProductCategory::query()->orderBy('name')->pluck('name', 'id'))->searchable(),
                Select::make('unit_id')->label('Unit')->required()->searchable()
                    ->options(fn () => Unit::query()->orderBy('code')->get()->mapWithKeys(fn (Unit $u) => [$u->id => $u->code.' - '.$u->name]))
                    ->default(fn () => Unit::query()->where('code', 'PCS')->value('id')),
                TextInput::make('hsn_sac')->label('HSN / SAC')->regex('/^\d{4}(\d{2}(\d{2})?)?$/')->maxLength(8),
                Select::make('gst_rate')->label('GST %')->options(fn ($state) => GstRate::options($state))->required()->default('18'),
            ]),
            Section::make('Rates')->columnSpanFull()->columns(3)->schema([
                TextInput::make('sales_rate')->numeric()->minValue(0)->prefix('₹'),
                TextInput::make('purchase_rate')->numeric()->minValue(0)->prefix('₹'),
                Toggle::make('rate_includes_tax')->label('Rates include GST')->inline(false),
            ]),
            Section::make('Opening stock & alerts')->columnSpanFull()->columns(3)->visible(fn ($get) => $get('type') !== 'service')->schema([
                TextInput::make('opening_qty')->numeric()->minValue(0)->default('0'),
                TextInput::make('opening_rate')->numeric()->minValue(0)->default('0')->prefix('₹'),
                TextInput::make('min_stock_alert')->label('Low stock alert at')->numeric()->minValue(0),
                Toggle::make('is_active')->label('Active')->default(true),
            ]),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['unit', 'category']);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->searchable()->toggleable(),
                TextColumn::make('category.name')->label('Category')->toggleable(),
                TextColumn::make('hsn_sac')->label('HSN/SAC')->summarize(Totals::count('Products')),
                TextColumn::make('gst_rate')->label('GST %')->suffix('%'),
                TextColumn::make('sales_rate')->label('Sales rate')->money('INR')->alignEnd(),
                TextColumn::make('stock')->label('Stock')->alignEnd()
                    ->state(fn (Product $record) => $record->isGoods()
                        ? (string) app(FifoStockService::class)->qtyOnHand($record)->strippedOfTrailingZeros().' '.$record->unit?->code
                        : '—')
                    ->summarize(Totals::stockValue()),
                IconColumn::make('is_active')->label('Active')->boolean()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('category_id')->label('Category')->options(fn () => ProductCategory::query()->pluck('name', 'id')),
                SelectFilter::make('type')->options(['goods' => 'Goods', 'service' => 'Service']),
                TernaryFilter::make('is_active')->label('Active'),
                Filter::make('low_stock')->label('Low stock only')->toggle()
                    ->query(fn (Builder $query) => $query->whereIn('products.id', Product::query()->lowStock()->select('products.id'))),
            ])
            ->recordActions([EditAction::make()->label(fn (): string => static::may('edit') ? 'Edit' : 'View')->authorize(fn (): bool => static::may('view'))]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
