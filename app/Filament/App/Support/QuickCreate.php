<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Actions\Masters\LedgerActions;
use App\Actions\Masters\ProductActions;
use App\Actions\Masters\SalesmanActions;
use App\Domain\Exceptions\DomainException;
use App\Enums\PartyType;
use App\Models\AccountGroup;
use App\Models\ProductCategory;
use App\Models\Unit;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * "+ Add new" inside dropdowns (customer, supplier, product, ledger, category):
 * the master is created through the same Actions as its own page.
 */
final class QuickCreate
{
    public static function party(Select $select, PartyType $type): Select
    {
        return $select
            ->createOptionForm(LedgerForm::components(true))
            ->createOptionModalHeading($type === PartyType::Customer ? 'New customer' : 'New supplier')
            ->createOptionUsing(fn (array $data): int => self::run(fn () => app(LedgerActions::class)->save($data, null, $type)->id));
    }

    public static function product(Select $select): Select
    {
        return $select
            ->createOptionForm([
                TextInput::make('name')->required()->maxLength(150),
                Textarea::make('description')->rows(2)->maxLength(1000),
                Select::make('type')->options(['goods' => 'Goods', 'service' => 'Service'])->default('goods')->required(),
                Select::make('unit_id')->label('Unit')->required()->searchable()
                    ->options(fn () => Unit::query()->orderBy('code')->get()->mapWithKeys(fn (Unit $u) => [$u->id => $u->code.' - '.$u->name]))
                    ->default(fn () => Unit::query()->where('code', 'PCS')->value('id')),
                TextInput::make('hsn_sac')->label('HSN / SAC')->regex('/^\d{4}(\d{2}(\d{2})?)?$/')->maxLength(8),
                Select::make('gst_rate')->label('GST %')->options(collect(config('billing.gst_rates'))->mapWithKeys(fn ($r) => [$r => $r.'%']))->required()->default('18'),
                TextInput::make('sales_rate')->numeric()->minValue(0)->prefix('₹'),
                TextInput::make('purchase_rate')->numeric()->minValue(0)->prefix('₹'),
            ])
            ->createOptionModalHeading('New product')
            ->createOptionUsing(fn (array $data): int => self::run(fn () => app(ProductActions::class)->save(array_map(
                fn ($v) => is_int($v) || is_float($v) ? (string) $v : $v, $data
            ))->id));
    }

    public static function salesman(Select $select): Select
    {
        return $select
            ->createOptionForm([TextInput::make('name')->required()->maxLength(100), TextInput::make('mobile')->tel()->maxLength(20)])
            ->createOptionModalHeading('New salesman')
            ->createOptionUsing(fn (array $data): int => self::run(fn () => app(SalesmanActions::class)->save($data)->id));
    }

    public static function ledger(Select $select): Select
    {
        return $select
            ->createOptionForm([
                TextInput::make('name')->label('Ledger name')->required()->maxLength(150),
                Select::make('group_id')->label('Group')->required()->searchable()
                    ->options(fn () => AccountGroup::query()->orderBy('name')->pluck('name', 'id')),
            ])
            ->createOptionModalHeading('New ledger')
            ->createOptionUsing(fn (array $data): int => self::run(fn () => app(LedgerActions::class)->save($data)->id));
    }

    public static function category(Select $select): Select
    {
        return $select
            ->createOptionForm([TextInput::make('name')->required()->maxLength(100)])
            ->createOptionModalHeading('New category')
            ->createOptionUsing(function (array $data): int {
                $name = trim((string) $data['name']);

                return self::run(function () use ($name) {
                    if (ProductCategory::query()->where('name', $name)->exists()) {
                        throw new DomainException('This category already exists.', 'VALIDATION_FAILED');
                    }

                    return ProductCategory::query()->create(['name' => $name])->id;
                });
            });
    }

    /** Shows business-rule errors in a notification and keeps the modal open. */
    private static function run(callable $fn): int
    {
        try {
            return (int) $fn();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }
}
