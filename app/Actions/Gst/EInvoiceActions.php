<?php

declare(strict_types=1);

namespace App\Actions\Gst;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Portal\EInvoiceAnswer;
use App\Domain\Gst\Portal\EInvoiceFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Domain\Saas\PlanGate;
use App\Models\Company;
use App\Models\EInvoice;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** E-invoices (module 28), used by web and API alike: file for the portal → IRN and QR code from the portal → cancel. */
final class EInvoiceActions
{
    public function __construct(private readonly PlanGate $gate) {}

    /** Posted bills and credit notes to registered buyers without an IRN. @return Builder<Voucher> */
    public static function candidates(): Builder
    {
        return Voucher::query()->posted()->whereIn('voucher_type', array_column(EInvoiceFile::TYPES, 'value'))
            ->where(fn (Builder $q) => $q->where('billing_gstin', '<>', '')->orWhereHas('party', fn ($p) => $p->where('gstin', '<>', '')))
            ->whereDoesntHave('eInvoice');
    }

    /** @param list<int> $voucherIds */
    public function file(Company $company, array $voucherIds): string
    {
        $this->assertAllowed($company);
        $vouchers = Voucher::query()->with(PortalDocument::RELATIONS)->whereIn('id', self::candidates()->whereIn('id', $voucherIds)->pluck('id'))->orderBy('date')->orderBy('id')->get();
        $file = new EInvoiceFile($company);
        $problems = [];
        foreach ($vouchers as $v) {
            if (($found = $file->problems($v)) !== []) {
                $problems[] = $v->voucher_number.': '.implode(', ', $found).'.';
            }
        }
        if ($problems !== [] || $vouchers->isEmpty()) {
            throw new DomainException($problems === [] ? 'Choose bills to registered buyers that have no e-invoice yet.' : 'Correct these first. '.implode(' ', array_slice($problems, 0, 10)), 'PORTAL_FILE_PROBLEMS', ['voucher_ids' => $problems]);
        }

        return $file->build($vouchers);
    }

    /** Notes the IRN of one bill. */
    public function record(Company $company, Voucher $voucher, EInvoiceAnswer $answer, ?User $user): EInvoice
    {
        $this->assertAllowed($company);
        $this->assertMatches($company, $voucher, $answer);

        return DB::transaction(function () use ($voucher, $answer, $user): EInvoice {
            Voucher::query()->whereKey($voucher->id)->lockForUpdate()->first();
            if (! self::candidates()->whereKey($voucher->id)->exists()) {
                throw new DomainException('An e-invoice can not be added to '.$voucher->voucher_number.': it already has one, is cancelled, or the buyer has no GSTIN.', 'EINVOICE_NOT_POSSIBLE');
            }
            if (EInvoice::query()->where('irn', $answer->irn)->exists()) {
                self::refuse('irn', 'This IRN is already in the register.');
            }

            return EInvoice::query()->create(['voucher_id' => $voucher->id, 'status' => EInvoice::ACTIVE, 'irn' => $answer->irn, 'ack_no' => $answer->ackNo,
                'ack_at' => $answer->ackAt, 'signed_qr' => $answer->signedQr, 'created_by' => $user?->id]);
        });
    }

    /**
     * Reads the file the portal gave after the upload and adds every IRN to its bill.
     *
     * @return array{added: int, skipped: list<string>}
     */
    public function import(Company $company, string $json, ?User $user): array
    {
        $added = 0;
        $skipped = [];
        foreach (EInvoiceAnswer::fromFile($json) as $a) {
            $vouchers = $a->docNo === null ? collect() : Voucher::query()->posted()->where('voucher_number', $a->docNo)
                ->whereIn('voucher_type', array_column(EInvoiceFile::TYPES, 'value'))->with('eInvoice')->get();
            // The same number can exist in another year or on a credit note: only the one that agrees with the QR code fits.
            $voucher = $vouchers->first(fn (Voucher $v): bool => $this->mismatch($company, $v, $a) === null);
            if ($voucher === null) {
                $first = $vouchers->first();
                $skipped[] = ($a->docNo ?? 'IRN '.substr($a->irn, 0, 10).'…').': '.($first === null ? 'no such bill here' : $this->mismatch($company, $first, $a));

                continue;
            }
            if ($voucher->eInvoice !== null) {
                $skipped[] = $a->docNo.': already has its e-invoice';

                continue;
            }
            try {
                $this->record($company, $voucher, $a, $user);
                $added++;
            } catch (DomainException $e) {
                $skipped[] = $a->docNo.': '.$e->getMessage();
            }
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    /** Notes a cancellation done on the portal. */
    public function cancel(EInvoice $invoice, int $reason, ?string $note = null, ?string $cancelledAt = null): EInvoice
    {
        if ($invoice->status !== EInvoice::ACTIVE) {
            throw new DomainException('Only an active e-invoice can be cancelled.', 'EINVOICE_NOT_ACTIVE');
        }
        $eway = $invoice->voucher()->firstOrFail()->ewayBill()->first();
        if ($eway?->canBeCancelledOnPortal()) {
            throw new DomainException('Cancel e-way bill '.$eway->number.' of this bill first.', 'HAS_EWAY_BILL');
        }
        $at = EwayBillActions::cancelTime($cancelledAt, CarbonImmutable::parse($invoice->ack_at), 'e-invoice');
        $invoice->fill(['status' => EInvoice::CANCELLED, 'cancelled_at' => $at, 'cancel_reason' => $reason, 'cancel_note' => $note])->save();

        return $invoice;
    }

    private function assertMatches(Company $company, Voucher $v, EInvoiceAnswer $a): void
    {
        $wrong = $this->mismatch($company, $v, $a);
        if ($wrong !== null) {
            self::refuse('signed_qr', 'The QR code does not belong to '.$v->voucher_number.': '.$wrong.'.');
        }
        if ($a->ackAt->isAfter(now()->addMinutes(5)) || $a->ackAt->isBefore($v->date->startOfDay())) {
            self::refuse('ack_at', 'The acknowledgement can not be older than the bill or in the future.');
        }
    }

    /** What in the QR code differs from the bill; null when it fits or there is no QR code. */
    private function mismatch(Company $company, Voucher $v, EInvoiceAnswer $a): ?string
    {
        $type = $v->voucher_type->value === 'credit_note' ? 'CRN' : 'INV';

        return match (true) {
            $a->sellerGstin !== null && $a->sellerGstin !== $company->gstin => 'it is of another seller, '.$a->sellerGstin,
            $a->docNo !== null && strcasecmp($a->docNo, (string) $v->voucher_number) !== 0 => 'it says number '.$a->docNo,
            $a->docType !== null && $a->docType !== $type => 'it is another kind of document',
            $a->total !== null && ! Money::of($a->total)->isEqualTo(Money::of($v->grand_total)) => 'its total is '.Money::format($a->total).', the bill has '.Money::format($v->grand_total),
            default => null,
        };
    }

    private function assertAllowed(Company $company): void
    {
        if (! $this->gate->allows($company->account, 'e_invoice')) {
            throw new DomainException('E-invoices are not part of your plan.', 'PLAN_LIMIT');
        }
    }

    private static function refuse(string $field, string $message): never
    {
        throw new DomainException($message, 'VALIDATION_FAILED', [$field => [$message]]);
    }
}
