<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Domain\Access\Access;
use App\Domain\Inventory\FifoStockService;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\Support\Totals;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Dashboard: products at or below their low-stock alert (module 18; the app's Low stock card). */
class LowStockProducts extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Access::can('dashboard.view');
    }

    public function table(Table $table): Table
    {
        return $table->heading('Low stock')
            ->query(fn () => Product::query()->lowStock()->with('unit')->orderBy('name'))
            ->defaultPaginationPageOption(5)->paginationPageOptions([5, 10, 25])
            ->emptyStateHeading('No products are below their low-stock alert')
            ->columns([
                TextColumn::make('name')->label('Product'),
                TextColumn::make('stock')->label('In stock')->alignEnd()->summarize(Totals::count('Products'))
                    ->state(fn (Product $record) => (string) app(FifoStockService::class)->qtyOnHand($record)->strippedOfTrailingZeros().' '.$record->unit?->code),
                TextColumn::make('min_stock_alert')->label('Alert at')->alignEnd()
                    ->formatStateUsing(fn ($state) => rtrim(rtrim((string) $state, '0'), '.')),
            ])
            ->recordUrl(fn (Product $record) => ProductResource::getUrl('edit', ['record' => $record]))
            ->headerActions([
                Action::make('all')->label('View all')->link()
                    ->url(fn () => ProductResource::getUrl('index', ['filters' => ['low_stock' => ['isActive' => true]]])),
            ]);
    }
}
