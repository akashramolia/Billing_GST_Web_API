<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Enums\VoucherType;
use App\Filament\App\Resources\CreditNotes\CreditNoteResource;
use App\Filament\App\Resources\CreditNotesWithoutStock\CreditNoteWithoutStockResource;
use App\Filament\App\Resources\DebitNotes\DebitNoteResource;
use App\Filament\App\Resources\DebitNotesWithoutStock\DebitNoteWithoutStockResource;
use App\Filament\App\Resources\Journals\JournalResource;
use App\Filament\App\Resources\Payments\PaymentResource;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Resources\Receipts\ReceiptResource;
use App\Filament\App\Resources\SalesInvoices\SalesInvoiceResource;
use App\Models\Voucher;

/** Web panel page for any voucher, by its type. */
final class VoucherLinks
{
    /** @return class-string<VoucherResourceBase> */
    public static function resource(VoucherType $type): string
    {
        return match ($type) {
            VoucherType::Sales => SalesInvoiceResource::class,
            VoucherType::Purchase => PurchaseResource::class,
            VoucherType::Receipt => ReceiptResource::class,
            VoucherType::Payment => PaymentResource::class,
            VoucherType::Journal => JournalResource::class,
            VoucherType::CreditNote => CreditNoteResource::class,
            VoucherType::DebitNote => DebitNoteResource::class,
        };
    }

    /** @return class-string<VoucherResourceBase> */
    public static function resourceOf(Voucher $voucher): string
    {
        return match (true) {
            $voucher->note_type !== 'financial' => self::resource($voucher->voucher_type),
            $voucher->voucher_type === VoucherType::CreditNote => CreditNoteWithoutStockResource::class,
            $voucher->voucher_type === VoucherType::DebitNote => DebitNoteWithoutStockResource::class,
            default => self::resource($voucher->voucher_type),
        };
    }

    public static function edit(Voucher $voucher): string
    {
        return self::resourceOf($voucher)::getUrl('edit', ['record' => $voucher]);
    }

    public static function create(VoucherType $type, ?int $partyId = null): string
    {
        return self::resource($type)::getUrl('create', $partyId !== null ? ['party' => $partyId] : []);
    }
}
