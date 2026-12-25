<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Products\Pages;

use App\Actions\Masters\ProductActions;
use App\Domain\Access\Access;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\App\Support\HistoryAction;
use App\Filament\App\Support\ReadOnlyWithoutEdit;
use App\Filament\App\Support\VoucherForm;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditProduct extends EditRecord
{
    use ReadOnlyWithoutEdit;
    use RunsDomainActions;

    protected static string $resource = ProductResource::class;

    /**
     * Never pass floats to the domain layer. @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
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

    /**
     * The GST % select uses keys like "18", but the decimal column loads as "18.00",
     * which left the box empty on edit. @param array<string, mixed> $data @return array<string, mixed>
     */
    public static function fillData(array $data): array
    {
        if (isset($data['gst_rate']) && $data['gst_rate'] !== '') {
            $data['gst_rate'] = VoucherForm::rateKey((string) $data['gst_rate']);
        }

        return $data;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return self::fillData($data);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->domain(fn () => app(ProductActions::class)->save(self::strings($data), Records::as($record, Product::class)));
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('stock')->label('Stock register')->icon('heroicon-o-queue-list')->visible(fn (): bool => Access::can('stock_reports.view'))
                    ->url(fn () => Reports::link(['report' => 'stock-register', 'product_id' => Records::as($this->record, Product::class)->id])),
                HistoryAction::make(),
                Action::make('delete')->visible(fn (): bool => ProductResource::may('delete'))->color('danger')->icon('heroicon-o-trash')->requiresConfirmation()
                    ->action(function () {
                        $this->domain(fn () => app(ProductActions::class)->delete(Records::as($this->record, Product::class)));
                        $this->redirect(ProductResource::getUrl());
                    }),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }
}
