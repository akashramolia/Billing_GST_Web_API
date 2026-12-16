<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Voucher;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/** Edit page behaviour for voucher resources: Tally-way edit via VoucherService; cancelled vouchers are read-only. */
trait EditsVoucher
{
    use RunsDomainActions;

    public function getTitle(): string|Htmlable
    {
        /** @var Voucher $v */
        $v = $this->getRecord();

        return $v->voucher_type->label().' '.$v->voucher_number.($v->isCancelled() ? ' (cancelled)' : '');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return VoucherForm::fill(Records::as($this->getRecord(), Voucher::class));
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $record = Records::as($record, Voucher::class);
        $type = static::getResource()::type();

        return $this->domain(fn () => app(VoucherService::class)->update(
            Records::company(), $record, VoucherInput::fromArray($type, VoucherForm::payload($data)), auth()->user()
        ));
    }

    protected function getHeaderActions(): array
    {
        return static::getResource()::recordMenu();
    }

    protected function getFormActions(): array
    {
        return Records::as($this->getRecord(), Voucher::class)->isCancelled() ? [] : parent::getFormActions();
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (Records::as($this->getRecord(), Voucher::class)->isCancelled()) {
            $this->form->disabled();
        }
    }
}
