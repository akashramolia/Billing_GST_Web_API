<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Accounting\PostingEngine;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Models\Company;
use App\Models\Product;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Saves what was read from Tally into the books, in short runs so no request or cron job takes long. */
final class SyncRunner
{
    public function __construct(
        private readonly CurrentCompany $current,
        private readonly TallyOutbox $outbox,
        private readonly FifoStockService $fifo,
        private readonly MasterApplier $masters,
        private readonly VoucherService $vouchers,
        private readonly PostingEngine $posting,
    ) {}

    /** Cron: companies with entries still to be saved, for when the customer's PC is off meanwhile. */
    public function runDue(int $seconds): void
    {
        $until = microtime(true) + $seconds;
        $due = TallyConnection::query()->withoutGlobalScopes()->where('status', TallyConnection::ACTIVE)
            ->whereHas('links', fn ($q) => $q->withoutGlobalScopes()->where('state', TallyLink::INCOMING))->get();
        foreach ($due as $connection) {
            $left = $until - microtime(true);
            if ($left < 1) {
                return;
            }
            $company = Company::query()->find($connection->company_id);
            if ($company !== null) {
                $this->current->runAs($company, fn () => $this->run($connection, $left));
            }
        }
    }

    /** One run at a time per company. @return bool whether entries are left */
    public function run(TallyConnection $connection, float $seconds): bool
    {
        $lock = Cache::lock('tally-sync:'.$connection->id, 300);
        if (! $lock->get()) {
            return true;
        }
        try {
            return $this->work($connection, microtime(true) + $seconds);
        } finally {
            $lock->release();
        }
    }

    /** One entry now, because the user pressed a button. */
    public function one(TallyConnection $connection, TallyLink $link, bool $takeTallys = false): void
    {
        $this->inBatch($connection, function (TallyNames $names, VoucherApplier $applier) use ($connection, $link, $takeTallys): void {
            $this->save($connection, $names, $applier, $link, $takeTallys);
        });
    }

    /** Deletes an entry here that was deleted in Tally. */
    public function deleteHere(TallyConnection $connection, TallyLink $link): void
    {
        $voucher = Voucher::query()->find($link->record_id);
        DB::transaction(function () use ($connection, $link, $voucher): void {
            if ($voucher !== null) {
                $this->outbox->applying(fn () => $this->vouchers->delete($voucher, $connection->user));
            }
            $link->delete();
        });
    }

    private function work(TallyConnection $connection, float $until): bool
    {
        $pending = fn (string $kind) => $connection->links()->where('kind', $kind)->where('state', TallyLink::INCOMING);
        if (! $connection->links()->where('state', TallyLink::INCOMING)->exists()) {
            return false;
        }
        $this->inBatch($connection, function (TallyNames $names, VoucherApplier $applier) use ($connection, $pending, $until): void {
            foreach ([TallyLink::LEDGER, TallyLink::ITEM, TallyLink::VOUCHER] as $kind) {
                while (($links = $pending($kind)->orderBy('date')->orderBy('tally_id')->limit(50)->get())->isNotEmpty()) {
                    foreach ($links as $link) {
                        if (microtime(true) > $until) {
                            return;
                        }
                        $this->save($connection, $names, $applier, $link);
                    }
                }
            }
        });

        return $connection->links()->where('state', TallyLink::INCOMING)->exists();
    }

    private function save(TallyConnection $connection, TallyNames $names, VoucherApplier $applier, TallyLink $link, bool $takeTallys = false): void
    {
        try {
            DB::transaction(function () use ($connection, $names, $applier, $link, $takeTallys): void {
                match (true) {
                    $link->kind !== TallyLink::VOUCHER => $this->masters->apply($connection, $names, $link),
                    $takeTallys => $applier->takeTallys($link),
                    default => $applier->apply($link),
                };
                $this->check($link);
                // An entry must never stay "coming from Tally": it would be tried forever and hold up all the others.
                if ($link->state === TallyLink::INCOMING) {
                    $link->attention('error', 'This could not be saved in Aristo. Please tell support.');
                }
            });
        } catch (DomainException $e) {
            $missing = in_array($e->errorCode, ['LEDGER_MISSING', 'ITEM_MISSING'], true);
            TallyLink::query()->findOrFail($link->id)->attention($missing ? 'missing' : 'refused', $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            TallyLink::query()->findOrFail($link->id)->attention('error', 'This could not be saved in Aristo. Please tell support.');
        }
    }

    /** A bill from Tally that was saved but does not add up here is shown to the user, not left for them to find. */
    private function check(TallyLink $link): void
    {
        if ($link->kind !== TallyLink::VOUCHER || ! $link->isFromTally() || $link->state !== TallyLink::SYNCED || $link->record_id === null) {
            return;
        }
        $voucher = Voucher::query()->find($link->record_id);
        $problem = $voucher !== null ? BillCheck::problem($voucher) : null;
        if ($problem !== null) {
            $link->attention('check', $problem);
        }
    }

    /** @param Closure(TallyNames, VoucherApplier): void $work */
    private function inBatch(TallyConnection $connection, Closure $work): void
    {
        // A run that was cut off left stock values to be worked out again.
        if ($connection->setting('stock_open', false)) {
            Product::query()->where('type', Product::TYPE_GOODS)->each(fn (Product $p) => $this->fifo->rebuild($p, true));
        }
        $this->mark($connection, true);

        $company = clone $this->current->require();
        // Tally lets stock go below zero, so its entries may too; the company's own setting stays as it is.
        $company->settings = array_merge($company->settings ?? [], ['allow_negative_stock' => true]);
        $names = new TallyNames($connection);
        $applier = new VoucherApplier($company, $connection->user, $names, new VoucherMapper($connection, $company, $names, $this->masters, $this->posting), $this->vouchers);

        $this->outbox->applying(fn () => $this->fifo->inBatch(fn () => $work($names, $applier)));
        $this->mark($connection, false);
    }

    private function mark(TallyConnection $connection, bool $open): void
    {
        $connection->putSetting('stock_open', $open);
        $connection->save();
    }
}
