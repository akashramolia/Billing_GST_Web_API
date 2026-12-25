<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherNumberService;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Product;
use App\Models\TallyLink;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\BigDecimal;

/** Saves one voucher read from Tally here, or compares it with ours when it was made here. */
final class VoucherApplier
{
    /** @param Company $company with negative stock allowed: Tally's entries are saved as they are */
    public function __construct(
        private readonly Company $company,
        private readonly ?User $user,
        private readonly TallyNames $names,
        private readonly VoucherMapper $mapper,
        private readonly VoucherService $vouchers,
    ) {}

    public function apply(TallyLink $link): void
    {
        $v = $link->data;
        if ($v === null) {
            throw new DomainException('Nothing was read from Tally for this entry.');
        }
        $ours = $link->record_id !== null ? Voucher::query()->find($link->record_id) : null;
        if ($link->origin === TallyLink::FROM_ARISTO) {
            $this->compare($link, $v, $ours);

            return;
        }

        $kind = $this->names->voucherKind($v['type']);
        $leftOut = match (true) {
            $kind === null => ['kind', "Aristo does not keep {$v['type']} entries."],
            $v['optional'] => ['optional', 'Marked optional in Tally, so it is not in the books.'],
            $v['cancelled'] && $ours === null => ['cancelled', 'Cancelled in Tally.'],
            default => null,
        };
        if ($leftOut !== null && $ours === null) {
            $link->fill(['state' => TallyLink::SKIPPED, 'reason' => $leftOut[0], 'message' => $leftOut[1]])->save();

            return;
        }
        if ($ours !== null && ($v['cancelled'] || $leftOut !== null)) {
            $this->vouchers->cancel($ours, $v['cancelled'] ? 'Cancelled in Tally' : 'Made optional in Tally', $this->user);
            $link->done();

            return;
        }
        if (! $v['balanced'] || $v['entries'] === []) {
            $link->attention('unreadable', 'Debit and credit of this entry did not match in what Tally sent.');

            return;
        }

        $in = $this->mapper->map($v, $ours);
        $fy = $this->vouchers->financialYearFor($this->company, $in->date);
        if ($ours !== null) {
            $link->done($this->change($ours, $in, $fy, $v)->id);

            return;
        }

        $same = Voucher::query()->ofType($in->type)->where('financial_year_id', $fy->id)->where('voucher_number', $this->plainNumber($in->type, $v))->first();
        $sameLink = $same !== null ? TallyLink::query()->where('connection_id', $link->connection_id)->where('kind', TallyLink::VOUCHER)->where('record_id', $same->id)->whereKeyNot($link->id)->first() : null;
        if ($same !== null && ($sameLink === null || $sameLink->tally_id === null)) {
            if (! $same->isCancelled() && $same->date->toDateString() === $v['date'] && Money::of($same->grand_total)->isEqualTo(self::total($v))) {
                $sameLink?->delete();
                $link->done($same->id);
            } else {
                $link->attention('same_number', "Aristo already has {$same->voucher_type->label()} {$same->voucher_number} dated {$same->date->format('d-m-Y')} for ₹ ".Money::format($same->grand_total)
                    .'. In Tally it is dated '.date('d-m-Y', (int) strtotime((string) $v['date'])).' for ₹ '.Money::format(self::total($v)).'.');
            }

            return;
        }
        $link->done($this->create($in, $fy, $v)->id);
    }

    /** Puts Tally's version in place of ours, whoever made the entry; from then on it is Tally's. */
    public function takeTallys(TallyLink $link): void
    {
        $v = $link->data ?? throw new DomainException('Nothing was read from Tally for this entry.');
        $ours = $link->record_id !== null ? Voucher::query()->find($link->record_id) : null;
        if ($ours === null && $link->reason === 'same_number') {
            $in = $this->mapper->map($v);
            $fy = $this->vouchers->financialYearFor($this->company, $in->date);
            $ours = Voucher::query()->ofType($in->type)->where('financial_year_id', $fy->id)->where('voucher_number', $this->plainNumber($in->type, $v))->first();
            TallyLink::query()->where('kind', TallyLink::VOUCHER)->where('record_id', $ours->id ?? 0)->whereKeyNot($link->id)->delete();
        }
        $link->origin = TallyLink::FROM_TALLY;
        $link->record_id = $ours?->id;
        $this->apply($link);
    }

    /** An entry made here, read back from Tally. @param array<string, mixed> $v */
    private function compare(TallyLink $link, array $v, ?Voucher $ours): void
    {
        $hash = VoucherReader::hash($v);
        if ($ours === null) {
            if ($v['cancelled']) {
                $link->done();
            } else {
                $link->attention('deleted_here', 'Deleted in Aristo, but it is still in Tally.');
            }

            return;
        }
        if ($link->tally_hash !== null && $link->tally_hash === $hash) {
            $link->done();

            return;
        }
        // Tally numbers its own voucher types itself. That matters for the numbers we give out on bills and notes; a receipt
        // or a purchase only needs to be found again.
        $renumbered = $v['number'] !== $ours->voucher_number;
        $ownNumber = in_array($ours->voucher_type, [VoucherType::Sales, VoucherType::CreditNote, VoucherType::DebitNote], true);
        $problem = match (true) {
            $renumbered && $ownNumber => ['number', "Tally gave this the number \"{$v['number']}\" instead of {$ours->voucher_number}. Set the voucher type in Tally to manual numbering."],
            $v['cancelled'] !== $ours->isCancelled() => ['changed', $v['cancelled'] ? 'Cancelled in Tally.' : 'Cancelled in Aristo, but not in Tally.'],
            ! $ours->isCancelled() && ! self::total($v)->isEqualTo(Money::of($ours->grand_total)) => ['changed', 'The total is ₹ '.Money::format(self::total($v)).' in Tally and ₹ '.Money::format($ours->grand_total).' in Aristo.'],
            $v['date'] !== $ours->date->toDateString() => ['changed', 'The date is '.date('d-m-Y', (int) strtotime((string) $v['date'])).' in Tally and '.$ours->date->format('d-m-Y').' in Aristo.'],
            // tally_hash is emptied when we send, so the first copy read back is taken as ours.
            $link->tally_hash !== null => ['changed', 'Changed in Tally after Aristo sent it.'],
            default => null,
        };
        if ($problem !== null) {
            $link->attention($problem[0], $problem[1]);

            return;
        }
        $link->tally_hash = $hash;
        $link->done();
        if ($renumbered) {
            $link->update(['message' => mb_substr("In Tally this has the number {$v['number']}.", 0, 500)]);
        }
    }

    /** @param array<string, mixed> $v */
    private function change(Voucher $ours, VoucherInput $in, FinancialYear $fy, array $v): Voucher
    {
        if ($ours->isCancelled() || $ours->voucher_type !== $in->type || $ours->financial_year_id !== $fy->id) {
            $this->vouchers->delete($ours, $this->user);

            return $this->create($in, $fy, $v);
        }

        return $this->vouchers->update($this->company, $ours, $this->numbered($in, $this->freeNumber($in->type, $fy, $v, $ours)), $this->user);
    }

    /** @param array<string, mixed> $v */
    private function create(VoucherInput $in, FinancialYear $fy, array $v): Voucher
    {
        $voucher = $this->vouchers->create($this->company, $this->numbered($in, $this->freeNumber($in->type, $fy, $v, null)), $this->user);
        if ($in->type === VoucherType::Sales) {
            // Tally keeps no fixed price for most items: the last one billed is a useful start here.
            foreach ($in->items as $item) {
                if ($item->productId !== null) {
                    Product::query()->whereKey($item->productId)->where('sales_rate', 0)->update(['sales_rate' => $item->rate]);
                }
            }
        }

        return $voucher;
    }

    private function numbered(VoucherInput $in, string $number): VoucherInput
    {
        return new VoucherInput(...[...get_object_vars($in), 'voucherNumber' => $number, 'importedNumber' => true]);
    }

    /**
     * Tally's number. Entries saved as a journal carry their Tally type ("Contra/5"), so they do not mix with journals.
     *
     * @param  array<string, mixed>  $v
     */
    private function plainNumber(VoucherType $type, array $v): string
    {
        $number = $v['number'] !== '' ? $v['number'] : 'T'.$v['id'];
        if ($type === VoucherType::Journal && $this->names->voucherKind($v['type']) !== 'journal') {
            $number = $v['type'].'/'.$number;
        }

        return mb_substr($number, 0, 40);
    }

    /** @param array<string, mixed> $v */
    private function freeNumber(VoucherType $type, FinancialYear $fy, array $v, ?Voucher $for): string
    {
        $number = $this->plainNumber($type, $v);
        // Tally may use a number twice: in two voucher types of one kind, or again each month.
        foreach ([$number, mb_substr($v['type'].'/'.$v['number'], 0, 40)] as $try) {
            if ($try !== '' && ! VoucherNumberService::used($fy, $type, $try, $for)) {
                return $try;
            }
        }

        return mb_substr($number, 0, 26).'/T'.$v['id'];
    }

    /** The bill total: what the party owes, or the money that moved. @param array<string, mixed> $v */
    public static function total(array $v): BigDecimal
    {
        $party = $v['party'] !== null ? TallyXml::key($v['party']) : null;
        $own = array_filter($v['entries'], fn ($e) => $party !== null && TallyXml::key($e['ledger']) === $party);
        $kind = TallyXml::key($v['type']);
        if ($own !== [] && ($v['items'] !== [] || preg_match('/sale|purchase|note|invoice|bill/', $kind))) {
            return Money::sum(array_column($own, 'amount'))->abs();
        }

        return Money::sum(array_filter(array_column($v['entries'], 'amount'), fn ($a) => ! str_starts_with($a, '-')));
    }
}
