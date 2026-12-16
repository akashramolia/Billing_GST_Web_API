<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Products\Pages;

use App\Actions\Masters\ProductActions;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditProduct extends EditRecord
{
    use RunsDomainActions;

    protected static string $resource = ProductResource::class;

    /** Never pass floats to the domain layer. @param array<string, mixed> $data @return array<string, mixed> */
    public static function strings(array $data): array
    {
        foreach (['gst_rate', 'purchase_rate', 'sales_rate', 'opening_qty', 'opening_rate', 'min_stock_alert'] as $k) {
            if (isset($data[$k]) && $data[$k] !== '') {
                $data[$k] = (string) $data[$k];
            } else {
                unset($data[$k]);
            }
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->domain(fn () => app(ProductActions::class)->save(self::strings($data), Records::as($record, Product::class)));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('stock')->label('Stock register')->icon('heroicon-o-queue-list')
                ->url(fn () => Reports::getUrl(['report' => 'stock-register', 'product_id' => Records::as($this->record, Product::class)->id])),
            Action::make('delete')->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                ->action(function () {
                    $this->domain(fn () => app(ProductActions::class)->delete(Records::as($this->record, Product::class)));
                    $this->redirect(ProductResource::getUrl());
                }),
        ];
    }
}
