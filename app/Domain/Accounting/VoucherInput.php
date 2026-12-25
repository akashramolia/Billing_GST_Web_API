<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Enums\VoucherType;

/** Validated voucher data, shared by web and API (STANDARDS §3). */
final readonly class VoucherInput
{
    /** Shown on web and app when a sales bill is saved without a customer (Akash 22 Dec). */
    public const CUSTOMER_REQUIRED = 'Choose a customer for this sales bill.';

    /** @param list<ItemInput> $items */
    public function __construct(
        public VoucherType $type,
        public string $date,
        public array $items,
        public ?int $seriesId = null,
        public ?int $partyLedgerId = null,
        public ?int $cashBankLedgerId = null,
        public ?int $mainLedgerId = null,
        public ?string $referenceNo = null,
        public ?string $referenceDate = null,
        public ?int $placeOfSupplyStateId = null,
        public bool $reverseCharge = false,
        public ?string $paymentTerms = null,
        public ?int $creditDays = null,
        public ?int $originalVoucherId = null,
        public ?string $noteType = null,
        public ?string $reason = null,
        public ?string $paymentMode = null,
        public ?string $chequeNo = null,
        public ?string $chequeDate = null,
        public ?string $narration = null,
        public ?string $billingName = null,
        public ?string $billingAddress = null,
        public ?string $billingMobile = null,
        public ?string $template = null,
        public ?string $clientUuid = null,
        public ?int $salesmanId = null,
        /** False when the form or app that sent this has no salesman field: an edit then keeps the one it had. */
        public bool $salesmanGiven = false,
        public bool $itcEligible = true,
        /** @var list<int>|null challans and proformas billed in this invoice; null keeps the ones it has */
        public ?array $sourceIds = null,
        /** Use this bill number instead of the next one (typed by the user, T-226, or from an import). */
        public ?string $voucherNumber = null,
        /** Keep this round-off (under ₹1 either way) so the total matches the bill as issued (imports only). */
        public ?string $roundOff = null,
        /** The number comes from an imported bill, so it is kept as it was issued. */
        public bool $importedNumber = false,
        /** Save the bill with exactly these tax figures (Tally sync only; never from a request). */
        public ?MirrorFigures $mirror = null,
        /** Marketplace whose sales this bill adds up, e.g. "meesho" (its import only; never from a request). Null keeps what the bill has. */
        public ?string $salesChannel = null,
        /** False = leave stock alone (marketplace import only; never from a request). Null keeps what the bill has. */
        public ?bool $movesStock = null,
    ) {}

    /** @param array<string, mixed> $a */
    public static function fromArray(VoucherType $type, array $a): self
    {
        $s = fn (string $k): ?string => isset($a[$k]) && $a[$k] !== '' ? (string) $a[$k] : null;
        $i = fn (string $k): ?int => isset($a[$k]) && $a[$k] !== '' ? (int) $a[$k] : null;

        return new self(
            type: $type,
            date: (string) $a['date'],
            items: array_values(array_map(fn ($row) => ItemInput::fromArray((array) $row), $a['items'] ?? $a['lines'] ?? [])),
            seriesId: $i('series_id'),
            partyLedgerId: $i('party_ledger_id'),
            cashBankLedgerId: $i('cash_bank_ledger_id'),
            mainLedgerId: $i('main_ledger_id') ?? $i('sales_ledger_id') ?? $i('purchase_ledger_id'),
            referenceNo: $s('reference_no'),
            referenceDate: $s('reference_date'),
            placeOfSupplyStateId: $i('place_of_supply_state_id'),
            reverseCharge: (bool) ($a['reverse_charge'] ?? false),
            paymentTerms: $s('payment_terms'),
            creditDays: $i('credit_days'),
            originalVoucherId: $i('original_voucher_id'),
            noteType: $s('note_type'),
            reason: $s('reason'),
            paymentMode: $s('payment_mode'),
            chequeNo: $s('cheque_no'),
            chequeDate: $s('cheque_date'),
            narration: $s('narration'),
            billingName: $s('billing_name'),
            billingAddress: $s('billing_address'),
            billingMobile: $s('billing_mobile'),
            template: $s('template'),
            clientUuid: $s('client_uuid'),
            salesmanId: $i('salesman_id'),
            salesmanGiven: array_key_exists('salesman_id', $a),
            itcEligible: (bool) ($a['itc_eligible'] ?? true),
            sourceIds: isset($a['source_voucher_ids']) ? array_values(array_unique(array_map(intval(...), (array) $a['source_voucher_ids']))) : null,
            voucherNumber: $s('voucher_number'),
        );
    }
}
