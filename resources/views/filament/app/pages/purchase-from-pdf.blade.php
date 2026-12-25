@php
    use App\Support\Money;
@endphp
<x-filament-panels::page>
    <style>
        .pbp { --line: #e5e7eb; --mut: #64748b; --soft: #F1F3FA; --p: #1B27C1; font-size: 13px; }
        html.dark .pbp { --line: rgba(255,255,255,.12); --mut: #a3a3a3; --soft: #262626; --p: #8A93FF; }
        .pbp-scroll { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; margin-top: 16px; }
        .pbp table { width: 100%; border-collapse: separate; border-spacing: 0; font-variant-numeric: tabular-nums; }
        .pbp th { background: var(--soft); color: var(--mut); font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; text-align: left; padding: 9px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .pbp td { padding: 7px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
        .pbp tfoot td { background: var(--soft); font-weight: 700; border-bottom: 0; }
        .pbp .n { text-align: right; white-space: nowrap; }
        .pbp tbody td.n { padding-top: 13px; }
        .pbp .mut { color: var(--mut); }
        .pbp .warn { color: #b45309; }
        .pbp .bad { color: #dc2626; }
        .pbp .good { color: #15803d; }
        html.dark .pbp .warn { color: #fbbf24; } html.dark .pbp .bad { color: #f87171; } html.dark .pbp .good { color: #4ade80; }
        .pbp input, .pbp select { border: 1px solid var(--line); border-radius: 8px; padding: 6px 9px; font-size: 13px; background: transparent; width: 100%; }
        .pbp select { padding: 6px 4px 6px 8px; min-width: 62px; } html.dark .pbp option { background: #171717; }
        .pbp input.r { text-align: right; }
        .pbp a, .pbp .lnk { color: var(--p); font-weight: 600; }
        .pbp p { margin: 0 0 6px; font-size: 14px; }
        .pbp .note { font-size: 12px; margin-top: 4px; }
        .pbp-sum { display: grid; grid-template-columns: auto auto; gap: 5px 28px; margin: 16px 0 0 auto; width: max-content; font-variant-numeric: tabular-nums; font-size: 14px; }
        .pbp-sum .t { font-weight: 700; font-size: 16px; }
        .pbp-bar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 18px; }
    </style>

    @if ($bill === [])
        @if ($done = $this->saved())
            <div class="pbp"><p class="good">Saved as {{ $done->voucher_number }}: {{ $done->party?->name }}, bill {{ $done->reference_no }}, ₹ {{ Money::format($done->grand_total) }}. <a href="{{ $this->voucherUrl($done->id) }}">Open purchase</a></p></div>
        @endif
        <form wire:submit="readPdf">
            {{ $this->form }}
            <div style="margin-top:16px">
                <x-filament::button type="submit" icon="heroicon-o-document-magnifying-glass">Read bill</x-filament::button>
            </div>
        </form>
    @else
        @php($c = $this->check())
        @php($rates = \App\Models\GstRate::options())
        <x-filament::section>
            <x-slot name="heading">Check the bill, then save</x-slot>
            <x-slot name="description">{{ $fileName }}</x-slot>
            <div class="pbp">
                @foreach ($c['warnings'] as $w)
                    <p class="warn">{{ $w }} @if ($loop->first && $c['voucher_id'])<a href="{{ $this->voucherUrl($c['voucher_id']) }}">Open it</a>@endif</p>
                @endforeach
                @foreach ($c['problems'] as $p)
                    <p class="bad">{{ $p }}</p>
                @endforeach
            </div>
            <div style="margin-top:10px">{{ $this->head }}</div>
            <div class="pbp">
                <div class="note">
                    @if ($c['supplier_id'])<span class="good">Supplier found in your list.</span>@elseif (trim((string) data_get($bill, 'supplier.name')) !== '')<span class="warn">New supplier, will be added when you save.</span>@endif
                    <span class="mut">@if (data_get($bill, 'supplier.gstin'))GSTIN {{ data_get($bill, 'supplier.gstin') }}.@endif @if (! $c['supplier_id']){{ data_get($bill, 'supplier.address') }}@endif</span>
                </div>
                <datalist id="pbp-products">
                    @foreach ($this->productNames() as $name)<option value="{{ $name }}"></option>@endforeach
                </datalist>
                <datalist id="pbp-ledgers">
                    @foreach ($this->ledgerNames() as $name)<option value="{{ $name }}"></option>@endforeach
                </datalist>
                <div class="pbp-scroll"><table>
                    <thead><tr><th>#</th><th style="min-width:236px">Product / charge</th><th>HSN / SAC</th><th style="min-width:84px">Qty</th><th style="min-width:92px">Unit</th><th style="min-width:96px">Rate</th><th style="min-width:66px">Disc %</th><th style="min-width:74px">GST %</th><th class="n">Amount</th><th class="n">GST</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($bill['items'] as $i => $item)
                            @php($l = $c['lines'][$i])
                            <tr wire:key="{{ $bill['client_uuid'] }}-{{ count($bill['items']) }}-{{ $i }}">
                                <td class="n mut">{{ $i + 1 }}</td>
                                <td>
                                    @if ($item['charge'])
                                        <input type="text" list="pbp-ledgers" aria-label="Charges ledger" maxlength="150" placeholder="{{ $l['ledger_name'] }}" wire:model.live.blur="bill.items.{{ $i }}.ledger">
                                        <div class="note">
                                            <div>Charge on the bill: {{ $item['bill_name'] }}</div>
                                            @if ($l['ledger_id'])<span class="good">Goes to this ledger</span>@else<span class="warn">New ledger, will be added</span>@endif
                                            <span class="mut">·</span> <button type="button" class="lnk" wire:click="toggleCharge({{ $i }})">It is a product</button>
                                        </div>
                                    @else
                                    <input type="text" list="pbp-products" aria-label="Product" maxlength="150" wire:model.live.blur="bill.items.{{ $i }}.name">
                                    <div class="note">
                                        @if ($l['product_id'])<span class="good">In your products</span>@else<span class="warn">New product, will be added</span>@endif
                                        @if (strcasecmp(trim((string) $item['name']), $item['bill_name']) !== 0)<span class="mut">· on the bill: {{ $item['bill_name'] }}</span>@endif
                                        <span class="mut">·</span> <button type="button" class="lnk" wire:click="toggleCharge({{ $i }})">It is a charge</button>
                                        @if ($item['description'])<div class="mut">{{ $item['description'] }}</div>@endif
                                    </div>
                                    @endif
                                </td>
                                <td class="mut" style="padding-top:13px">{{ $item['hsn_sac'] ?? '–' }}</td>
                                <td><input class="r" type="text" inputmode="decimal" aria-label="Quantity" wire:model.live.blur="bill.items.{{ $i }}.qty"></td>
                                <td>@if ($item['charge'])@elseif ($l['product_id'])<div style="padding-top:6px">{{ $this->units()[$item['unit_id']] ?? '' }}</div>@else<select aria-label="Unit" wire:model.live="bill.items.{{ $i }}.unit_id">@foreach ($this->units() as $id => $code)<option value="{{ $id }}">{{ $code }}</option>@endforeach</select>@endif</td>
                                <td><input class="r" type="text" inputmode="decimal" aria-label="Rate" wire:model.live.blur="bill.items.{{ $i }}.rate"></td>
                                <td><input class="r" type="text" inputmode="decimal" aria-label="Discount %" wire:model.live.blur="bill.items.{{ $i }}.discount_pct"></td>
                                <td><select aria-label="GST %" wire:model.live="bill.items.{{ $i }}.gst_rate"><option value="">–</option>@foreach (array_keys($rates) as $rate)<option value="{{ $rate }}">{{ $rate }}</option>@endforeach @if (filled($item['gst_rate']) && ! isset($rates[$item['gst_rate']]))<option value="{{ $item['gst_rate'] }}">{{ $item['gst_rate'] }}</option>@endif</select></td>
                                <td class="n">{{ Money::format($l['taxable']) }}</td>
                                <td class="n">{{ Money::format($l['tax']) }}</td>
                                <td class="n">@if (count($bill['items']) > 1)<button type="button" class="lnk" title="Remove line" aria-label="Remove line" wire:click="removeLine({{ $i }})">✕</button>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @php($t = $c['totals'])
                    <tfoot><tr><td></td><td colspan="2">Total</td><td class="n">{{ $t['qty'] }}</td><td colspan="4"></td><td class="n">{{ Money::format($t['taxable']) }}</td><td class="n">{{ Money::format(Money::sum([$t['cgst'], $t['sgst'], $t['igst']])) }}</td><td></td></tr></tfoot>
                </table></div>
                <div class="pbp-sum">
                    <span class="mut">Amount before GST</span><span class="n">{{ Money::format($t['taxable']) }}</span>
                    @if (Money::of($t['igst'])->isPositive())
                        <span class="mut">IGST</span><span class="n">{{ Money::format($t['igst']) }}</span>
                    @else
                        <span class="mut">CGST</span><span class="n">{{ Money::format($t['cgst']) }}</span>
                        <span class="mut">SGST</span><span class="n">{{ Money::format($t['sgst']) }}</span>
                    @endif
                    <span class="mut">Round off</span><span class="n">{{ Money::format($t['round_off']) }}</span>
                    <span class="t">Bill total</span><span class="n t">₹ {{ Money::format($t['total']) }}</span>
                    @if ($c['matches'])<span></span><span class="n good">Same as the PDF</span>@endif
                </div>
                <div class="pbp-bar">
                    <x-filament::button wire:click="saveBill" icon="heroicon-o-check" color="success" :disabled="$c['problems'] !== []">Save purchase bill</x-filament::button>
                    <x-filament::button color="gray" wire:click="discard">Choose another PDF</x-filament::button>
                </div>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
