<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Model;

/** Create page behaviour for voucher resources: prefill from ?from= (duplicate), save via VoucherService. */
trait CreatesVoucher
{
    use RunsDomainActions;

    protected function fillForm(): void
    {
        $from = request()->integer('from');
        $source = $from ? Voucher::query()->where('voucher_type', static::getResource()::type()->value)->find($from) : null;
        if ($source === null) {
            parent::fillForm();

            return;
        }
        $data = VoucherForm::fill($source);
        $data['date'] = now()->toDateString();
        unset($data['reference_no'], $data['reference_date']);
        $this->form->fill($data);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $type = static::getResource()::type();

        return $this->domain(fn () => app(VoucherService::class)->create(
            Records::company(), VoucherInput::fromArray($type, VoucherForm::payload($data)), auth()->user()
        ));
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Saved as '.Records::as($this->getRecord(), Voucher::class)->voucher_number;
    }
}
