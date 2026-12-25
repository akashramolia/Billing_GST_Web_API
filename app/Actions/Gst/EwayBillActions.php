<?php

declare(strict_types=1);

namespace App\Actions\Gst;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Portal\EwayBillFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Domain\Saas\PlanGate;
use App\Models\Company;
use App\Models\EwayBill;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** E-way bills (module 28), used by web and API alike: transport details → file for the portal → number from the portal → cancel. */
final class EwayBillActions
{
    public function __construct(private readonly PlanGate $gate) {}

    /** Posted vouchers with goods that have no e-way bill number yet. @return Builder<Voucher> */
    public static function candidates(): Builder
    {
        return Voucher::query()->posted()->whereIn('voucher_type', array_column(EwayBillFile::TYPES, 'value'))
            ->where(fn (Builder $q) => $q->whereNull('note_type')->orWhere('note_type', '<>', 'financial'))
            ->whereHas('items.product', fn ($q) => $q->withTrashed()->where('type', '<>', 'service'))
            ->whereDoesntHave('ewayBill', fn ($q) => $q->where('status', EwayBill::ACTIVE));
    }

    /**
     * Saves how the goods travel. A second save changes the same record until the portal gave its number.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDetails(Company $company, Voucher $voucher, array $data, ?User $user): EwayBill
    {
        $this->assertAllowed($company);
        $d = $this->checked($voucher, $data);

        return DB::transaction(function () use ($voucher, $d, $user): EwayBill {
            Voucher::query()->whereKey($voucher->id)->lockForUpdate()->first(); // two saves at once give one record
            if (! self::candidates()->whereKey($voucher->id)->exists()) {
                throw new DomainException('An e-way bill can not be made for '.$voucher->voucher_number.': it already has one, is cancelled, or has no goods.', 'EWAY_BILL_NOT_POSSIBLE');
            }
            $bill = EwayBill::query()->where('voucher_id', $voucher->id)->where('status', EwayBill::PENDING)->first()
                ?? new EwayBill(['voucher_id' => $voucher->id, 'status' => EwayBill::PENDING, 'created_by' => $user?->id]);
            $bill->fill($d)->save();

            return $bill;
        });
    }

    /**
     * The JSON file for the portal.
     *
     * @param  list<int>  $voucherIds
     */
    public function file(Company $company, array $voucherIds): string
    {
        $this->assertAllowed($company);
        $bills = EwayBill::query()->where('status', EwayBill::PENDING)->whereIn('voucher_id', $voucherIds)
            ->with(array_map(fn (string $r): string => 'voucher.'.$r, PortalDocument::RELATIONS))->orderBy('voucher_id')->get();
        $file = new EwayBillFile($company);
        $problems = [];
        foreach (Voucher::query()->with(PortalDocument::RELATIONS)->findMany($voucherIds) as $v) {
            $found = $file->problems($v);
            if (! $bills->contains('voucher_id', $v->id)) {
                array_unshift($found, 'transport details are missing');
            }
            if ($found !== []) {
                $problems[] = $v->voucher_number.': '.implode(', ', $found).'.';
            }
        }
        if ($problems !== [] || $bills->isEmpty()) {
            throw new DomainException($problems === [] ? 'Choose bills with transport details first.' : 'Correct these first. '.implode(' ', array_slice($problems, 0, 10)), 'PORTAL_FILE_PROBLEMS', ['voucher_ids' => $problems]);
        }

        return $file->build($bills);
    }

    /** Notes the number the portal gave. */
    public function recordNumber(EwayBill $bill, string $number, ?string $generatedAt = null, ?string $validUntil = null): EwayBill
    {
        $number = (string) preg_replace('/\D/', '', $number);
        if (strlen($number) !== 12) {
            self::refuse('number', 'An e-way bill number has 12 digits.');
        }
        if ($bill->status !== EwayBill::PENDING) {
            throw new DomainException('This e-way bill already has a number.', 'EWAY_BILL_HAS_NUMBER');
        }
        if (EwayBill::query()->where('number', $number)->exists()) {
            self::refuse('number', 'This e-way bill number is already in the register.');
        }
        $at = CarbonImmutable::parse($generatedAt ?? 'now');
        if ($at->isAfter(now()->addMinutes(5)) || $at->isBefore($bill->voucher()->firstOrFail()->date->startOfDay())) {
            self::refuse('generated_at', 'The e-way bill can not be older than the bill or in the future.');
        }
        $until = $validUntil !== null ? CarbonImmutable::parse($validUntil) : self::validUntil($at, $bill->distance_km, $bill->vehicle_type);
        if ($until->isBefore($at)) {
            self::refuse('valid_until', '"Valid until" is before the e-way bill was made.');
        }
        $bill->fill(['number' => $number, 'generated_at' => $at, 'valid_until' => $until, 'status' => EwayBill::ACTIVE])->save();

        return $bill;
    }

    /** One day for every 200 km (20 km for over dimensional cargo), each day ending at midnight. */
    public static function validUntil(CarbonImmutable $from, int $km, string $vehicleType = 'R'): CarbonImmutable
    {
        return $from->addDays(max(1, (int) ceil($km / ($vehicleType === 'O' ? 20 : 200))))->setTime(23, 59);
    }

    /** Notes a cancellation done on the portal. */
    public function cancel(EwayBill $bill, int $reason, ?string $note = null, ?string $cancelledAt = null): EwayBill
    {
        if ($bill->status !== EwayBill::ACTIVE) {
            throw new DomainException('Only an active e-way bill can be cancelled.', 'EWAY_BILL_NOT_ACTIVE');
        }
        $at = self::cancelTime($cancelledAt, CarbonImmutable::parse($bill->generated_at), 'e-way bill');
        $bill->fill(['status' => EwayBill::CANCELLED, 'cancelled_at' => $at, 'cancel_reason' => $reason, 'cancel_note' => $note])->save();

        return $bill;
    }

    /** Both portals cancel only within 24 hours. */
    public static function cancelTime(?string $cancelledAt, CarbonImmutable $made, string $what): CarbonImmutable
    {
        $at = CarbonImmutable::parse($cancelledAt ?? 'now');
        if ($at->isAfter(now()->addMinutes(5)) || $at->isBefore($made)) {
            self::refuse('cancelled_at', "The cancellation can not be before the {$what} or in the future.");
        }
        if ($at->isAfter($made->addDay())) {
            self::refuse('cancelled_at', "The portal cancels an {$what} only within 24 hours. If you cancelled it in time, enter that date and time.");
        }

        return $at;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function checked(Voucher $voucher, array $data): array
    {
        $clean = fn (string $k, bool $code = false): ?string => blank($data[$k] ?? null) ? null : ($code ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $data[$k])) : trim((string) $data[$k]));
        $mode = (int) ($data['transport_mode'] ?? 1);
        $d = [
            'transport_mode' => $mode, 'distance_km' => (int) ($data['distance_km'] ?? 0),
            'transporter_id' => $clean('transporter_id', true), 'transporter_name' => $clean('transporter_name'),
            'transport_doc_no' => $clean('transport_doc_no'), 'transport_doc_date' => $clean('transport_doc_date'),
            'vehicle_no' => $mode === 1 ? $clean('vehicle_no', true) : null, 'vehicle_type' => $mode === 1 ? $clean('vehicle_type') ?? 'R' : 'R',
        ];
        [$d['sub_type'], $d['sub_type_text']] = EwayBillFile::subType($voucher);
        if ($voucher->voucher_type->isMemo() && isset($data['sub_type'])) {
            $d['sub_type'] = (int) $data['sub_type'];
            $d['sub_type_text'] = $d['sub_type'] === 8 ? $clean('sub_type_text') ?? $d['sub_type_text'] : null;
        }
        if ($mode === 1 && $d['vehicle_no'] === null && $d['transporter_id'] === null) {
            self::refuse('vehicle_no', 'Enter the vehicle number, or the transporter ID if the transporter adds the vehicle.');
        }
        if ($d['vehicle_no'] !== null && ! preg_match('/^(?=.*\d)(?=.*[A-Z])[A-Z0-9]{7,15}$/', $d['vehicle_no'])) {
            self::refuse('vehicle_no', 'Enter the vehicle number like GJ05AB1234.');
        }
        if ($d['transporter_id'] !== null && strlen($d['transporter_id']) !== 15) {
            self::refuse('transporter_id', 'A transporter ID has 15 letters and digits (GSTIN or TRANSIN).');
        }
        if ($mode !== 1 && ($d['transport_doc_no'] === null || $d['transport_doc_date'] === null)) {
            self::refuse('transport_doc_no', 'Rail, air and ship need the transport document number and its date.');
        }
        if ($d['transport_doc_date'] !== null && $d['transport_doc_date'] < $voucher->date->toDateString()) {
            self::refuse('transport_doc_date', 'The transport document can not be older than the bill.');
        }

        return $d;
    }

    /** Validation of the transport details for web and API. @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'transport_mode' => ['required', 'in:'.implode(',', array_keys(EwayBill::MODES))],
            'distance_km' => ['required', 'integer', 'min:0', 'max:4000'],
            'transporter_id' => ['nullable', 'string', 'max:20'],
            'transporter_name' => ['nullable', 'string', 'max:100'],
            'transport_doc_no' => ['nullable', 'string', 'max:15'],
            'transport_doc_date' => ['nullable', 'date_format:Y-m-d'],
            'vehicle_no' => ['nullable', 'string', 'max:20'],
            'vehicle_type' => ['nullable', 'in:R,O'],
            'sub_type' => ['nullable', 'in:'.implode(',', array_keys(EwayBill::CHALLAN_TYPES))],
            'sub_type_text' => ['nullable', 'string', 'max:20'],
        ];
    }

    public static function isAboveLimit(Voucher $v): bool
    {
        return Money::of($v->grand_total)->isGreaterThan((string) config('billing.eway_bill_above'));
    }

    private function assertAllowed(Company $company): void
    {
        if (! $this->gate->allows($company->account, 'eway_bill')) {
            throw new DomainException('E-way bills are not part of your plan.', 'PLAN_LIMIT');
        }
    }

    private static function refuse(string $field, string $message): never
    {
        throw new DomainException($message, 'VALIDATION_FAILED', [$field => [$message]]);
    }
}
