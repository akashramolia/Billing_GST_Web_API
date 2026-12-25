<?php

declare(strict_types=1);

namespace App\Domain\Gst\Portal;

use App\Domain\Exceptions\DomainException;
use App\Models\EInvoice;
use App\Models\EwayBill;
use App\Models\Voucher;

/** Keeps a voucher equal to what the GST portals hold for it (module 28). Called by VoucherService. */
final class PortalDocuments
{
    /** Before an edit or cancel. */
    public function assertChangeable(Voucher $v): void
    {
        if (EInvoice::query()->where('voucher_id', $v->id)->where('status', EInvoice::ACTIVE)->exists()) {
            throw new DomainException($v->voucher_number.' has an e-invoice, so it can not be changed. Cancel the e-invoice first; after 24 hours make a credit note instead.', 'HAS_EINVOICE');
        }
        $eway = EwayBill::query()->where('voucher_id', $v->id)->where('status', EwayBill::ACTIVE)->first();
        if ($eway?->canBeCancelledOnPortal()) {
            throw new DomainException($v->voucher_number.' has e-way bill '.$eway->number.'. Cancel the e-way bill first.', 'HAS_EWAY_BILL');
        }
    }

    /** Numbers given by the portals stay in the registers. */
    public function assertDeletable(Voucher $v): void
    {
        $this->assertChangeable($v);
        if (EInvoice::query()->where('voucher_id', $v->id)->exists() || EwayBill::query()->where('voucher_id', $v->id)->whereNotNull('number')->exists()) {
            throw new DomainException($v->voucher_number.' is in the e-invoice or e-way bill register, so it can not be deleted. Cancel it instead.', 'HAS_PORTAL_DOCUMENT');
        }
    }
}
