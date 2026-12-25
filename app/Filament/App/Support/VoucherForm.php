<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\PostingEngine;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\LineInput;
use App\Enums\BillRefType;
use App\Enums\GroupNature;
use App\Enums\PartyType;
use App\Enums\PaymentMode;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\GstRate;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Salesman;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/** Voucher entry forms of every voucher type (modules 11-15, 26). */
final class VoucherForm
{
    /** @return array<int, mixed> */
    public static function components(VoucherType $type, bool $withoutStock = false): array
    {
        return match (true) {
            $withoutStock => self::ledgerNote($type),
            $type->hasLedgerLines() => self::expense($type),
            $type === VoucherType::StockJournal => self::stock(),
            $type->hasItems() => self::itemVoucher($type),
            $type === VoucherType::Journal => self::journal(),
            default => self::cashVoucher($type),
        };
    }

    /** The bill number can be typed or changed (T-226); left empty on a new voucher it is given automatically. */
    private static function number(VoucherType $type): TextInput
    {
        $label = match ($type) {
            VoucherType::Sales => 'Bill no.',
            VoucherType::DeliveryChallan, VoucherType::PurchaseChallan => 'Challan no.',
            VoucherType::Proforma => 'Proforma no.',
            default => 'Voucher no.',
        };

        return TextInput::make('voucher_number')->label($label)
            ->placeholder('Automatic')->maxLength($type->isSalesSide() && $type->hasItems() ? 16 : 40)
            ->required(fn (string $operation): bool => $operation === 'edit')
            ->helperText(fn (string $operation): ?string => $operation === 'create' ? 'Leave empty for the next number.' : null);
    }

    // ---------------------------------------------------------------- item vouchers

    /** Fields every item voucher starts with. @return array<int, mixed> */
    private static function noteHeader(VoucherType $type): array
    {
        return [
            Select::make('original_voucher_id')->label($type === VoucherType::CreditNote ? 'Against invoice' : 'Against purchase bill')
                ->searchable()
                ->options(fn (Get $get) => Voucher::query()->posted()
                    ->where('voucher_type', ($type === VoucherType::CreditNote ? VoucherType::Sales : VoucherType::Purchase)->value)
                    ->when($get('party_ledger_id'), fn ($q, $p) => $q->where('party_ledger_id', $p))
                    ->latest('date')->limit(200)->pluck('voucher_number', 'id')),
            TextInput::make('reason')->required()->maxLength(255)->columnSpan(2),
        ];
    }

    private static function partyField(VoucherType $type, PartyType $partyType): Select
    {
        return QuickCreate::party(Select::make('party_ledger_id')->label($type->isSalesSide() ? 'Customer' : 'Supplier'), $partyType)
            ->options(fn () => self::parties($partyType))->searchable()->live()
            ->hint(fn ($state) => self::balanceHint($state))->hintColor('info')
            // Every sales bill needs a customer (Akash 22 Dec); there is no cash sale without a party any more.
            ->required()
            ->validationMessages($type === VoucherType::Sales ? ['required' => VoucherInput::CUSTOMER_REQUIRED] : [])
            ->afterStateUpdated(function (Set $set, $state) {
                $party = $state ? Ledger::query()->find($state) : null;
                $set('place_of_supply_state_id', $party?->state_id);
                if ($party?->credit_days) {
                    $set('credit_days', $party->credit_days);
                }
            })->columnSpan(2);
    }

    /** Credit / debit note for a rate difference or discount: ledgers and amounts, no products and no stock. @return array<int, mixed> */
    private static function ledgerNote(VoucherType $type): array
    {
        return [
            Hidden::make('note_type')->default('financial'),
            Section::make()->columnSpanFull()->columns(4)->schema([
                self::number($type),
                DateInput::make('date')->required()->default(now()->toDateString())->live(onBlur: true),
                self::partyField($type, $type->isSalesSide() ? PartyType::Customer : PartyType::Supplier),
                Select::make('place_of_supply_state_id')->label('Place of supply')->options(fn () => CompanyFields::states())->searchable()->live(),
                ...self::noteHeader($type),
                TextInput::make('reference_no')->label('Reference no.')->maxLength(50),
                DateInput::make('reference_date')->label('Reference date'),
            ]),
            Repeater::make('items')->columnSpanFull()->label('Lines')->required()->minItems(1)->defaultItems(1)->reorderable(false)
                ->columns(12)->live(debounce: 500)
                ->schema([
                    QuickCreate::ledger(Select::make('ledger_id')->label('Ledger'))->options(fn () => self::noteLedgers())->searchable()->required()->live()
                        ->default(fn () => Ledger::system($type === VoucherType::CreditNote ? SystemLedger::SalesReturn : SystemLedger::PurchaseReturn)->id)->columnSpan(4),
                    TextInput::make('amount')->label('Amount before GST')->numeric()->minValue(0.01)->required()->prefix('₹')->columnSpan(3),
                    Select::make('gst_rate')->label('GST %')->options(fn ($state) => GstRate::options($state, ''))->default('0')->required()->columnSpan(2),
                    TextInput::make('description')->label('Description')->maxLength(255)->columnSpan(3),
                ]),
            Grid::make(3)->columnSpanFull()->schema([
                Textarea::make('narration')->rows(3)->columnSpan(2),
                Placeholder::make('totals')->label('Totals')->content(fn (Get $get) => self::totalsHtml($type, $get)),
            ]),
        ];
    }

    /** @return array<int, mixed> */
    private static function itemVoucher(VoucherType $type): array
    {
        $isNote = in_array($type, [VoucherType::CreditNote, VoucherType::DebitNote], true);
        $partyType = $type->isSalesSide() ? PartyType::Customer : PartyType::Supplier;

        return [
            Section::make()->columnSpanFull()->columns(4)->schema([
                self::number($type),
                DateInput::make('date')->required()->default(now()->toDateString())->live(onBlur: true),
                self::partyField($type, $partyType),
                Select::make('place_of_supply_state_id')->label('Place of supply')->options(fn () => CompanyFields::states())->searchable()->live(),
                TextInput::make('reference_no')->label(match ($type) {
                    VoucherType::Purchase => 'Supplier bill no.', VoucherType::PurchaseChallan => 'Supplier challan no.', default => 'Reference no.'
                })
                    ->required($type === VoucherType::Purchase)->maxLength(50),
                DateInput::make('reference_date')->label(match ($type) {
                    VoucherType::Purchase => 'Bill date', VoucherType::PurchaseChallan => 'Challan date', default => 'Reference date'
                }),
                TextInput::make('credit_days')->numeric()->minValue(0)->visible(in_array($type, [VoucherType::Sales, VoucherType::Purchase], true)),
                ...($type->isSalesSide() ? [self::salesman()] : []),
                Select::make('template')->label('Invoice design')->visible($type === VoucherType::Sales)
                    ->options(InvoiceDesigns::options())
                    ->placeholder(fn () => 'Company default ('.(InvoiceDesigns::options()[app(CurrentCompany::class)->get()?->setting('invoice_template') ?? 'classic'] ?? 'Classic').')')
                    ->helperText('Leave on company default to follow Settings → Default invoice design.')->columnSpan(2),
                Toggle::make('reverse_charge')->inline(false)->visible($type === VoucherType::Purchase),
                ...($type->sources() !== [] ? [self::sources($type)] : []),
                ...($isNote ? [...self::noteHeader($type), Hidden::make('note_type')->default('item')] : []),
            ]),
            Repeater::make('items')->columnSpanFull()->label('Items')->defaultItems(1)->reorderable(false)
                ->required(fn (Get $get): bool => blank($get('charges')))->minItems(fn (Get $get): int => blank($get('charges')) ? 1 : 0)
                ->addActionLabel('Add item')
                // 17 columns, so "28" fits in GST % and a lakh amount in Amount (T-228).
                ->columns(17)->live(debounce: 500)
                ->schema([
                    QuickCreate::product(Select::make('product_id')->label('Product / service'))->options(fn () => Product::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                        ->searchable()->required()->live()->columnSpan(5)
                        ->afterStateUpdated(function (Get $get, Set $set, $state) use ($type) {
                            $p = $state ? Product::query()->find($state) : null;
                            if ($p) {
                                $set('rate', (string) ($type->isSalesSide() ? $p->sales_rate : $p->purchase_rate));
                                $set('gst_rate', self::rateKey((string) $p->gst_rate));
                                $set('discount_pct', '0');
                                $set('qty', '1');
                                $set('description', $p->description);
                            }
                            $set('line_amount', self::lineAmount($get, $type));
                        }),
                    TextInput::make('qty')->numeric()->minValue(0)->default('1')->required()->columnSpan(2)
                        ->afterStateUpdated(fn (Get $get, Set $set) => $set('line_amount', self::lineAmount($get, $type))),
                    TextInput::make('rate')->numeric()->minValue(0)->required()->columnSpan(3)
                        ->afterStateUpdated(fn (Get $get, Set $set) => $set('line_amount', self::lineAmount($get, $type))),
                    TextInput::make('discount_pct')->label('Disc %')->numeric()->minValue(0)->maxValue(100)->default('0')->columnSpan(2)
                        ->afterStateUpdated(fn (Get $get, Set $set) => $set('line_amount', self::lineAmount($get, $type))),
                    Select::make('gst_rate')->label('GST %')->options(fn ($state) => GstRate::options($state, ''))->placeholder('–')->columnSpan(2)
                        ->afterStateUpdated(fn (Get $get, Set $set) => $set('line_amount', self::lineAmount($get, $type))),
                    // T-214: the amount (after discount, before GST) can be typed, e.g. to round it; the rate is worked back from it.
                    TextInput::make('line_amount')->label('Amount')->numeric()->minValue(0)->prefix('₹')->columnSpan(3)
                        ->helperText('Type an amount to work out the rate')
                        ->dehydrated(false)->live(onBlur: true)
                        ->afterStateHydrated(fn (Get $get, Set $set) => $set('line_amount', self::lineAmount($get, $type)))
                        ->afterStateUpdated(function (Get $get, Set $set, $state) use ($type) {
                            $rate = self::rateFromAmount($get, $type, (string) $state);
                            if ($rate !== null) {
                                $set('rate', $rate);
                            }
                            $set('line_amount', self::lineAmount($get, $type));
                        }),
                    Hidden::make('source_id')->dehydrated(false),
                    TextInput::make('description')->label('Description')->placeholder('Shown under the item name on the invoice')->maxLength(255)->columnSpanFull(),
                ]),
            ...($type === VoucherType::Purchase ? [self::purchaseCharges()] : []),
            Grid::make(3)->columnSpanFull()->schema([
                Textarea::make('narration')->rows(3)->columnSpan(2),
                Placeholder::make('totals')->label('Totals')->content(fn (Get $get, ?Voucher $record) => $record !== null && ($record->isManagedInTally() || self::charges($record) !== []) ? self::savedTotals($record) : self::totalsHtml($type, $get)),
            ]),
        ];
    }

    /** Loading, freight and the like on the supplier's bill: booked to an expense ledger, not to a product (T-273). */
    private static function purchaseCharges(): Repeater
    {
        return Repeater::make('charges')->columnSpanFull()->label('Charges (loading, freight, packing)')->defaultItems(0)->reorderable(false)
            ->addActionLabel('Add charge')->columns(12)->live(debounce: 500)
            ->schema([
                QuickCreate::ledger(Select::make('ledger_id')->label('Charges ledger'))->options(fn () => self::costLedgers(VoucherType::GstExpense))->searchable()->required()->live()->columnSpan(4),
                TextInput::make('amount')->label('Amount before GST')->numeric()->minValue(0.01)->required()->prefix('₹')->columnSpan(3),
                Select::make('gst_rate')->label('GST %')->options(fn ($state) => GstRate::options($state, ''))->default('18')->required()->columnSpan(2),
                TextInput::make('description')->label('Name on the bill')->maxLength(255)->columnSpan(3),
                Hidden::make('hsn_sac'),
            ]);
    }

    private static function salesman(): Select
    {
        return QuickCreate::salesman(Select::make('salesman_id')->label('Salesman'))->searchable()->placeholder('None')
            ->options(fn ($state) => Salesman::query()->where(fn ($q) => $q->where('is_active', true)->when($state, fn ($w, $id) => $w->orWhere('id', $id)))->orderBy('name')->pluck('name', 'id'));
    }

    /** Open challans and proformas of the party. Choosing one brings its items into the bill (module 26). */
    private static function sources(VoucherType $type): Select
    {
        return Select::make('source_voucher_ids')->multiple()->live()->columnSpan(2)
            ->label($type === VoucherType::Sales ? 'Delivery challan / proforma' : 'Purchase challan')
            ->placeholder(fn (Get $get, string $operation) => $operation === 'edit' ? 'None' : (filled($get('party_ledger_id')) ? 'Bill open ones' : 'Choose the party first'))
            // Which challans a saved bill carries is changed by cancelling it and billing again.
            ->disabled(fn (Get $get, string $operation): bool => $operation === 'edit' || blank($get('party_ledger_id')))
            ->options(fn (Get $get, string $operation) => Voucher::query()->posted()
                ->whereIn('voucher_type', array_map(fn (VoucherType $t) => $t->value, $type->sources()))
                ->where('party_ledger_id', $get('party_ledger_id'))
                ->when($operation === 'edit', fn ($q) => $q->whereIn('id', (array) $get('source_voucher_ids')), fn ($q) => $q->whereNull('billed_in_id'))
                ->orderBy('date')->get()->mapWithKeys(fn (Voucher $v) => [$v->id => $v->voucher_number.' · '.$v->date->format('d-m-Y').' · ₹ '.Money::format($v->grand_total)]))
            ->afterStateUpdated(function (Get $get, Set $set, ?array $state): void {
                // Rows typed by hand stay; rows of challans no longer chosen go.
                $rows = array_filter($get('items') ?? [], fn ($r) => ! empty($r['product_id']) && empty($r['source_id']));
                foreach (Voucher::query()->with('items')->whereIn('id', $state ?? [])->orderBy('date')->get() as $v) {
                    foreach (self::fill($v)['items'] as $row) {
                        $rows[(string) Str::uuid()] = $row + ['source_id' => $v->id];
                    }
                }
                $set('items', $rows);
            });
    }

    // ---------------------------------------------------------------- GST expense / fixed asset

    /** Ledgers with an amount before GST, bought from a supplier or paid on the spot. @return array<int, mixed> */
    private static function expense(VoucherType $type): array
    {
        $asset = $type === VoucherType::AssetPurchase;

        return [
            Section::make()->columnSpanFull()->columns(4)->schema([
                self::number($type),
                DateInput::make('date')->required()->default(now()->toDateString())->live(onBlur: true),
                self::partyField($type, PartyType::Supplier)->required(fn (Get $get): bool => blank($get('cash_bank_ledger_id'))),
                Select::make('cash_bank_ledger_id')->label('Paid from (cash / bank)')->options(fn () => self::cashBankLedgers())->searchable()->live()
                    ->placeholder('Not paid yet')->helperText('Leave empty to pay the supplier later.')->columnSpan(2),
                TextInput::make('reference_no')->label('Supplier bill no.')->maxLength(50),
                DateInput::make('reference_date')->label('Bill date'),
                Select::make('place_of_supply_state_id')->label('Supplier state')->options(fn () => CompanyFields::states())->searchable()->live()
                    ->helperText('Another state means IGST.'),
                Toggle::make('itc_eligible')->label('Claim input tax credit')->default(true)->inline(false)->live()
                    ->helperText('Off: the GST is added to the cost.'),
            ]),
            Repeater::make('items')->columnSpanFull()->label($asset ? 'Assets' : 'Expenses')->required()->minItems(1)->defaultItems(1)->reorderable(false)
                ->addActionLabel($asset ? 'Add asset' : 'Add expense')->columns(14)->live(debounce: 500)
                ->schema([
                    QuickCreate::ledger(Select::make('ledger_id')->label($asset ? 'Fixed asset ledger' : 'Expense ledger'))->options(fn () => self::costLedgers($type))->searchable()->required()->live()->columnSpan(4),
                    TextInput::make('hsn_sac')->label('HSN / SAC')->regex('/^\d{4}(\d{2}(\d{2})?)?$/')->maxLength(8)->columnSpan(2),
                    TextInput::make('amount')->label('Amount before GST')->numeric()->minValue(0.01)->required()->prefix('₹')->columnSpan(3),
                    Select::make('gst_rate')->label('GST %')->options(fn ($state) => GstRate::options($state, ''))->default('18')->required()->columnSpan(2),
                    TextInput::make('description')->label('Description')->maxLength(255)->columnSpan(3),
                ]),
            Grid::make(3)->columnSpanFull()->schema([
                Textarea::make('narration')->rows(3)->columnSpan(2),
                Placeholder::make('totals')->label('Totals')->content(fn (Get $get) => self::totalsHtml($type, $get)),
            ]),
        ];
    }

    // ---------------------------------------------------------------- stock voucher

    /** @return array<int, mixed> */
    private static function stock(): array
    {
        return [
            Section::make()->columnSpanFull()->columns(4)->schema([
                self::number(VoucherType::StockJournal),
                DateInput::make('date')->required()->default(now()->toDateString()),
                TextInput::make('reason')->required()->maxLength(255)->datalist(self::STOCK_REASONS)->columnSpan(2),
            ]),
            Repeater::make('items')->columnSpanFull()->label('Items')->required()->minItems(1)->defaultItems(1)->reorderable(false)
                ->addActionLabel('Add item')->columns(14)->live(debounce: 500)
                ->schema([
                    Select::make('dr_cr')->label('In / out')->options(['cr' => 'Stock out', 'dr' => 'Stock in'])->default('cr')->required()->selectablePlaceholder(false)->live()->columnSpan(3),
                    QuickCreate::product(Select::make('product_id')->label('Product'))->options(fn () => Product::query()->where('is_active', true)->where('type', 'goods')->orderBy('name')->pluck('name', 'id'))
                        ->searchable()->required()->live()->columnSpan(5)
                        ->afterStateUpdated(fn (Set $set, $state) => $set('rate', $state ? (string) Product::query()->whereKey($state)->value('purchase_rate') : null)),
                    TextInput::make('qty')->numeric()->minValue(0.001)->required()->columnSpan(2),
                    TextInput::make('rate')->label('Cost rate')->numeric()->minValue(0)->prefix('₹')->columnSpan(4)
                        ->visible(fn (Get $get): bool => $get('dr_cr') === 'dr')->helperText('Empty: the last cost of the product.'),
                    TextInput::make('narration')->label('Note')->maxLength(255)->columnSpanFull(),
                ]),
            Textarea::make('narration')->rows(3)->columnSpanFull(),
        ];
    }

    private const STOCK_REASONS = ['Damaged', 'Expired', 'Free sample', 'Own use', 'Stock count difference', 'Production', 'Moved to another branch'];

    // ---------------------------------------------------------------- receipt / payment

    /** @return array<int, mixed> */
    private static function cashVoucher(VoucherType $type): array
    {
        return [
            Section::make()->columnSpanFull()->columns(4)->schema([
                self::number($type),
                DateInput::make('date')->required()->default(now()->toDateString()),
                Select::make('cash_bank_ledger_id')->label($type === VoucherType::Receipt ? 'Received in (cash / bank)' : 'Paid from (cash / bank)')
                    ->options(fn () => self::cashBankLedgers())->required()->searchable()->live()->hint(fn ($state) => self::balanceHint($state))->hintColor('info')->columnSpan(2),
                Select::make('payment_mode')->options(collect(PaymentMode::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()]))->default('cash')->required()->live(),
                TextInput::make('reference_no')->label('UTR / transaction no.')->maxLength(50),
                TextInput::make('cheque_no')->visible(fn (Get $get) => $get('payment_mode') === 'cheque')->maxLength(20),
                DateInput::make('cheque_date')->visible(fn (Get $get) => $get('payment_mode') === 'cheque'),
            ]),
            Repeater::make('items')->columnSpanFull()->label($type === VoucherType::Receipt ? 'Received from' : 'Paid to')->required()->minItems(1)->defaultItems(1)
                ->addActionLabel('Add party / ledger')->reorderable(false)->columns(6)->live(debounce: 500)
                ->schema([
                    QuickCreate::ledger(Select::make('ledger_id')->label('Party / ledger'))->options(fn ($state) => self::allLedgersExceptCashBank(is_numeric($state) ? (int) $state : null))->searchable()->required()->live()->hint(fn ($state) => self::balanceHint($state))->hintColor('info')->columnSpan(4),
                    TextInput::make('amount')->numeric()->minValue(0.01)->required()->columnSpan(2),
                    Repeater::make('allocations')->label('Bill-wise adjustment')->columnSpanFull()->columns(6)->defaultItems(0)
                        ->addActionLabel('Adjust against a bill')
                        ->visible(fn (Get $get) => filled($get('ledger_id')) && (bool) Ledger::query()->whereKey($get('ledger_id'))->value('maintain_bill_by_bill'))
                        ->schema([
                            Select::make('type')->options([
                                BillRefType::Against->value => 'Against bill', BillRefType::Advance->value => 'Advance', BillRefType::OnAccount->value => 'On account',
                            ])->default('against')->required()->live()->columnSpan(2),
                            Select::make('bill_reference_id')->label('Bill')->columnSpan(2)
                                ->visible(fn (Get $get) => $get('type') === 'against')->required(fn (Get $get) => $get('type') === 'against')
                                ->options(fn (Get $get) => self::pendingBills((int) $get('../../ledger_id'))),
                            TextInput::make('amount')->numeric()->minValue(0.01)->required()->columnSpan(2),
                        ]),
                ]),
            Grid::make(3)->columnSpanFull()->schema([
                Textarea::make('narration')->rows(3)->columnSpan(2),
                Placeholder::make('total')->label('Total')->content(fn (Get $get) => '₹ '.Money::format(Money::sum(array_map(fn ($r) => (string) ($r['amount'] ?? '0') ?: '0', $get('items') ?? [])))),
            ]),
        ];
    }

    // ---------------------------------------------------------------- journal

    /** @return array<int, mixed> */
    private static function journal(): array
    {
        return [
            Section::make()->columnSpanFull()->columns(4)->schema([
                self::number(VoucherType::Journal),
                DateInput::make('date')->required()->default(now()->toDateString()),
            ]),
            Repeater::make('items')->columnSpanFull()->label('Lines')->addActionLabel('Add line')->required()->minItems(2)->defaultItems(2)->reorderable(false)->columns(12)->live(debounce: 500)
                ->schema([
                    Select::make('dr_cr')->label('Dr / Cr')->options(['dr' => 'Dr', 'cr' => 'Cr'])->required()->default('dr')->selectablePlaceholder(false)->columnSpan(2),
                    QuickCreate::ledger(Select::make('ledger_id')->label('Ledger'))->options(fn () => Ledger::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))->searchable()->required()->live()->hint(fn ($state) => self::balanceHint($state))->hintColor('info')->columnSpan(5),
                    TextInput::make('amount')->numeric()->minValue(0.01)->required()->columnSpan(2),
                    TextInput::make('narration')->label('Line note')->maxLength(255)->columnSpan(3),
                ]),
            Grid::make(3)->columnSpanFull()->schema([
                Textarea::make('narration')->rows(3)->columnSpan(2),
                Placeholder::make('balance')->label('Dr / Cr')->content(function (Get $get) {
                    $dr = Money::sum(array_map(fn ($r) => ($r['dr_cr'] ?? '') === 'dr' ? ((string) ($r['amount'] ?? '') ?: '0') : '0', $get('items') ?? []));
                    $cr = Money::sum(array_map(fn ($r) => ($r['dr_cr'] ?? '') === 'cr' ? ((string) ($r['amount'] ?? '') ?: '0') : '0', $get('items') ?? []));
                    $ok = $dr->isEqualTo($cr);

                    return new HtmlString('Dr ₹ '.Money::format($dr).' · Cr ₹ '.Money::format($cr).($ok ? '' : ' <span style="color:#dc2626">(not balanced)</span>'));
                }),
            ]),
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** Clean form state into the API/domain payload shape. @param array<string, mixed> $data @return array<string, mixed> */
    public static function payload(array $data): array
    {
        $num = fn ($v) => $v === null || $v === '' ? null : (string) $v;
        // Charges of a purchase bill have their own rows on the form; they are lines like the others.
        $data['items'] = [...array_values($data['items'] ?? []), ...array_values($data['charges'] ?? [])];
        unset($data['charges']);
        $data['items'] = array_values(array_map(function ($row) use ($num) {
            foreach (['qty', 'rate', 'discount_pct', 'gst_rate', 'amount'] as $k) {
                if (array_key_exists($k, $row)) {
                    $row[$k] = $num($row[$k]);
                }
            }
            $row['allocations'] = array_values(array_map(fn ($a) => array_merge($a, ['amount' => $num($a['amount'] ?? null)]), $row['allocations'] ?? []));
            if ($row['allocations'] === []) {
                unset($row['allocations']);
            }

            return $row;
        }, $data['items']));
        foreach (['date', 'reference_date', 'cheque_date'] as $k) {
            if (! empty($data[$k])) {
                $data[$k] = substr((string) $data[$k], 0, 10);
            }
        }

        return $data;
    }

    /** Form state from a saved voucher (edit / duplicate). @return array<string, mixed> */
    public static function fill(Voucher $voucher): array
    {
        $voucher->loadMissing(['items', 'sources']);
        $data = $voucher->only([
            'salesman_id', 'itc_eligible',
            'party_ledger_id', 'cash_bank_ledger_id', 'reference_no', 'place_of_supply_state_id', 'reverse_charge', 'payment_terms',
            'credit_days', 'original_voucher_id', 'note_type', 'reason', 'cheque_no', 'narration', 'billing_name', 'billing_mobile', 'template',
        ]);
        $data['voucher_number'] = $voucher->voucher_number;
        $data['date'] = $voucher->date->toDateString();
        $data['reference_date'] = $voucher->reference_date?->toDateString();
        $data['cheque_date'] = $voucher->cheque_date?->toDateString();
        $data['payment_mode'] = $voucher->payment_mode?->value;
        $data['items'] = $voucher->items->reject(fn ($i) => $i->isOtherCharge($voucher) || $i->isPurchaseCharge($voucher))->values()->map(fn ($i) => [
            'product_id' => $i->product_id, 'ledger_id' => $i->ledger_id, 'hsn_sac' => $i->hsn_sac, 'description' => $i->description,
            'qty' => (string) $i->qty, 'rate' => (string) $i->rate, 'discount_pct' => (string) $i->discount_pct, 'gst_rate' => $i->gst_rate !== null ? self::rateKey((string) $i->gst_rate) : null,
            // A line without a product (note without stock) is typed before GST.
            'amount' => (string) ($voucher->hasLedgerLines() ? $i->taxable_amount : $i->line_total), 'dr_cr' => $i->dr_cr, 'narration' => $i->narration,
            'allocations' => $i->allocations ?? [],
        ])->all();
        $data['charges'] = $voucher->items->filter(fn ($i) => $i->isPurchaseCharge($voucher))->values()->map(fn ($i) => [
            'ledger_id' => $i->ledger_id, 'amount' => (string) $i->taxable_amount, 'gst_rate' => self::rateKey((string) $i->gst_rate),
            'description' => $i->description, 'hsn_sac' => $i->hsn_sac,
        ])->all();

        $data['source_voucher_ids'] = $voucher->sources->pluck('id')->all();

        return $data;
    }

    /** "18.00" -> "18" to match the GST rate options. */
    public static function rateKey(string $rate): string
    {
        return (string) Money::of($rate)->strippedOfTrailingZeros();
    }

    /** The line's input for the GST engine from the repeater row (rate includes tax only on the sales side, as in VoucherService). */
    private static function lineInput(Get $get, VoucherType $type, ?string $rate = null): LineInput
    {
        $product = filled($get('product_id')) ? Product::query()->find($get('product_id')) : null;
        $gstRate = (string) ($get('gst_rate') ?: ($product !== null ? (string) $product->gst_rate : '0'));

        return new LineInput(
            qty: (string) Money::of((string) ($get('qty') ?: '0')),
            rate: (string) Money::of($rate ?? (string) ($get('rate') ?: '0')),
            discountPct: (string) Money::of((string) ($get('discount_pct') ?: '0')),
            gstRate: (string) Money::of($gstRate),
            rateIncludesTax: (bool) $product?->rate_includes_tax && $type->isSalesSide(),
        );
    }

    /** Taxable amount of the row (after discount, before GST), as the server works it out. */
    public static function lineAmount(Get $get, VoucherType $type): ?string
    {
        try {
            return (string) app(GstCalculator::class)->line(self::lineInput($get, $type), false)->taxable;
        } catch (Throwable) {
            return null;
        }
    }

    /** Rate (4 dp) that gives the typed amount, or null when it can't be worked out (no qty, 100% discount, not a number). */
    public static function rateFromAmount(Get $get, VoucherType $type, string $amount): ?string
    {
        try {
            if (trim($amount) === '') {
                return null;
            }

            return app(GstCalculator::class)->rateForTaxable(self::lineInput($get, $type, '0'), (string) Money::of(trim($amount)));
        } catch (Throwable) {
            return null;
        }
    }

    private static function totalsHtml(VoucherType $type, Get $get): HtmlString
    {
        $company = app(CurrentCompany::class)->get();
        $items = array_values(array_filter([...array_values($get('items') ?? []), ...array_values($get('charges') ?? [])], fn ($r) => ! empty($r['product_id']) || (! empty($r['ledger_id']) && ! empty($r['amount']))));
        if ($company === null || $items === []) {
            return new HtmlString('—');
        }
        try {
            $state = self::payload(['date' => $get('date') ?: now()->toDateString(), 'items' => $items,
                'party_ledger_id' => $get('party_ledger_id'), 'place_of_supply_state_id' => $get('place_of_supply_state_id'),
                'note_type' => $get('note_type'), 'cash_bank_ledger_id' => $get('cash_bank_ledger_id'), 'reverse_charge' => (bool) $get('reverse_charge')]);
            $calc = app(VoucherService::class)->calculate($company, VoucherInput::fromArray($type, $state));
        } catch (Throwable $e) {
            return new HtmlString('<span style="color:#dc2626">'.e($e->getMessage()).'</span>');
        }

        return self::totalsTable($calc['totals'], $calc['is_interstate']);
    }

    /** Charges after tax on a bill from Tally (module 24): [name, amount]. @return list<array{0: string, 1: string}> */
    private static function charges(Voucher $v): array
    {
        return array_values($v->loadMissing('items.ledger')->items->filter(fn ($i) => $i->isOtherCharge($v))
            ->map(fn ($i) => [e($i->description ?? $i->ledger->name ?? ''), (string) $i->line_total])->all());
    }

    /** A bill from Tally shows Tally's own figures, which can differ from ours by a rounding. */
    private static function savedTotals(Voucher $v): HtmlString
    {
        return self::totalsTable(['taxable' => $v->taxable_total, 'cgst' => $v->cgst_total, 'sgst' => $v->sgst_total, 'igst' => $v->igst_total,
            'round_off' => $v->round_off, 'grand_total' => $v->grand_total], $v->is_interstate, self::charges($v));
    }

    /**
     * @param  array<string, mixed>  $t
     * @param  list<array{0: string, 1: string}>  $charges
     */
    private static function totalsTable(array $t, bool $interstate, array $charges = []): HtmlString
    {
        $rows = [['Taxable', $t['taxable']]];
        if ($interstate) {
            $rows[] = ['IGST', $t['igst']];
        } else {
            $rows[] = ['CGST', $t['cgst']];
            $rows[] = ['SGST', $t['sgst']];
        }
        array_push($rows, ...$charges);
        $rows[] = ['Round off', $t['round_off']];
        $html = '<table style="width:100%;font-size:14px">';
        foreach ($rows as [$l, $v]) {
            $html .= '<tr><td>'.$l.'</td><td style="text-align:right">₹ '.Money::format($v).'</td></tr>';
        }
        $html .= '<tr style="font-weight:700;font-size:16px"><td>Grand total</td><td style="text-align:right">₹ '.Money::format($t['grand_total']).'</td></tr></table>';

        return new HtmlString($html);
    }

    /** "Balance: ₹ 1,234.00 Dr" for the picked ledger (T-059). */
    public static function balanceHint(mixed $ledgerId): ?string
    {
        if (blank($ledgerId) || ! is_numeric($ledgerId)) {
            return null;
        }
        $ledger = Ledger::query()->find((int) $ledgerId);
        if ($ledger === null) {
            return null;
        }
        $b = app(LedgerBalances::class)->balance($ledger);

        return 'Balance: ₹ '.Money::format($b->abs()).' '.($b->isNegative() ? 'Cr' : 'Dr');
    }

    /** @return array<int, string> */
    private static function parties(PartyType $type): array
    {
        return Ledger::query()->where('party_type', $type->value)->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public static function cashBankLedgers(): array
    {
        $ids = array_merge(
            AccountGroup::query()->where('system_key', 'cash_in_hand')->first()?->descendantIds() ?? [],
            AccountGroup::query()->where('system_key', 'bank_accounts')->first()?->descendantIds() ?? [],
        );

        return Ledger::query()->whereIn('group_id', $ids)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    private static function allLedgersExceptCashBank(?int $chosen = null): array
    {
        // Cash drawn from a bank (bank statement import) has the Cash ledger on its line, so the chosen one stays in the list.
        return Ledger::query()->where('is_active', true)->whereNotIn('id', array_diff(array_keys(self::cashBankLedgers()), [$chosen]))->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Ledgers a note without stock can post to: everything but cash, bank and parties. @return array<int, string> */
    private static function noteLedgers(): array
    {
        return Ledger::query()->where('is_active', true)->whereNull('party_type')->whereNotIn('id', array_keys(self::cashBankLedgers()))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Ledgers an expense or fixed asset voucher can post to. @return array<int, string> */
    private static function costLedgers(VoucherType $type): array
    {
        $groups = $type === VoucherType::AssetPurchase
            ? AccountGroup::query()->where('system_key', 'fixed_assets')->first()?->descendantIds() ?? []
            : AccountGroup::query()->where('nature', GroupNature::Expense->value)->pluck('id')->all();

        return Ledger::query()->where('is_active', true)->whereIn('group_id', $groups)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    private static function pendingBills(int $ledgerId): array
    {
        if ($ledgerId === 0) {
            return [];
        }
        $posting = app(PostingEngine::class);

        return BillReference::query()->where('ledger_id', $ledgerId)->where('ref_type', BillRefType::New->value)->orderBy('bill_date')->get()
            ->mapWithKeys(fn (BillReference $b) => [$b->id => $b->bill_no.' · '.$b->bill_date->format('d-m-Y').' · pending ₹ '.Money::format($posting->outstanding($b))])
            ->all();
    }
}
