<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Enums\VoucherType;
use App\Filament\Concerns\RunsDomainActions;
use App\Filament\Support\Records;
use App\Models\Ledger;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Model;

/** Create page behaviour for voucher resources: prefill from ?from= (duplicate) or ?party=, save via VoucherService. */
trait CreatesVoucher
{
    use RunsDomainActions;

    protected function fillForm(): void
    {
        if ($this->fillFromChallans()) {
            return;
        }
        $from = request()->integer('from');
        $source = $from ? Voucher::query()->where('voucher_type', static::getResource()::type()->value)->find($from) : null;
        if ($source === null) {
            parent::fillForm();
            $this->prefillParty(request()->integer('party'));

            return;
        }
        $data = VoucherForm::fill($source);
        $data['date'] = now()->toDateString();
        unset($data['voucher_number'], $data['reference_no'], $data['reference_date'], $data['source_voucher_ids']);
        $this->form->fill($data);
    }

    /** ?bill=12,15 from a challan or proforma: a bill with their items (module 26). */
    private function fillFromChallans(): bool
    {
        $type = static::getResource()::type();
        $ids = array_filter(array_map(intval(...), explode(',', request()->string('bill')->toString())));
        $sources = $ids === [] || $type->sources() === [] ? collect() : Voucher::query()->posted()->whereNull('billed_in_id')
            ->whereIn('voucher_type', array_map(fn (VoucherType $t) => $t->value, $type->sources()))
            ->whereIn('id', $ids)->orderBy('date')->orderBy('id')->get();
        if ($sources->isEmpty()) {
            return false;
        }
        $data = VoucherForm::fill($sources->firstOrFail());
        $data['date'] = now()->toDateString();
        $data['source_voucher_ids'] = $sources->pluck('id')->all();
        $data['items'] = $sources->flatMap(fn (Voucher $v) => array_map(fn (array $row) => $row + ['source_id' => $v->id], VoucherForm::fill($v)['items']))->all();
        unset($data['voucher_number'], $data['reference_no'], $data['reference_date']);
        $this->form->fill($data);

        return true;
    }

    /** ?party= from a client or supplier page: start the voucher for that party (same as the app's "New sales invoice"). */
    private function prefillParty(int $partyId): void
    {
        $party = $partyId > 0 ? Ledger::query()->whereNotNull('party_type')->find($partyId) : null;
        if ($party === null) {
            return;
        }
        $this->data['party_ledger_id'] = $party->id;
        $this->data['place_of_supply_state_id'] = $party->state_id;
        if ($party->credit_days) {
            $this->data['credit_days'] = $party->credit_days;
        }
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
