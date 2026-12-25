{{-- Miracle format: laid out like a Miracle accounting "TAX INVOICE" print (module 19). --}}
@php
    $inter = $v->is_interstate;
    $Money = \App\Support\Money::class;
    $taxTotal = $Money::sum([$v->cgst_total, $v->sgst_total, $v->igst_total]);
    $plainWords = fn ($x) => preg_replace('/^Rupees /', '', $Money::inWords($x));
    $pct = fn ($x) => $Money::format($x, 2);
    // Tax lines by GST rate, as Miracle prints "Central Tax 9.00%" / "State/UT Tax 9.00%".
    $byRate = [];
    foreach ($hsn as $h) {
        $k = (string) $h['rate'];
        $byRate[$k] ??= ['rate' => $Money::of($h['rate']), 'cgst' => $Money::zero(), 'sgst' => $Money::zero(), 'igst' => $Money::zero()];
        foreach (['cgst', 'sgst', 'igst'] as $t) {
            $byRate[$k][$t] = $byRate[$k][$t]->plus($h[$t]);
        }
    }
    $memo = $v->cash_bank_ledger_id ? 'Cash Memo' : 'Debit Memo';
    $copyShort = trim(strtok($copy, ' ') ?: '');
    $cols = $showDiscount ? 8 : 7;
    // Header and footer repeat on every page (T-214): the header is the item table's <thead>, the footer is fixed
    // to the page bottom, and FixedPagePdf works out the empty item rows that bring the totals down onto it.
    $f = ($frame ?? []) + ['footer' => 0, 'filler' => 0, 'footer_only' => false];
    $filler = (float) $f['filler'];
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8">
<style>
    @page { margin: 22.5pt 25.5pt {{ 22.5 + $f['footer'] }}pt 25.5pt; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 7.5px; color: #000; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 2px 4px; vertical-align: top; }
    .box { border: 0.7px solid #000; }
    .bl { border-left: 0.7px solid #000; }
    .br { border-right: 0.7px solid #000; }
    .bt { border-top: 0.7px solid #000; }
    .bb { border-bottom: 0.7px solid #000; }
    .num { text-align: right; }
    .c { text-align: center; }
    .b { font-weight: bold; }
    .i { font-style: italic; }
    .sp { letter-spacing: 0.8px; }
    .grey { background: #e6e6e6; }
    .items td { border-left: 0.7px solid #000; }
    .items td:first-child { border-left: 0.7px solid #000; }
    .items td:last-child { border-right: 0.7px solid #000; }
    .items table td, .items table td:first-child, .items table td:last-child { border-left: none; border-right: none; }
    .items table td.bl { border-left: 0.7px solid #000; }
    .items table td.br { border-right: 0.7px solid #000; }
    tr { page-break-inside: avoid; }
    tr.pdf-filler td { padding: 0; }
    thead { display: table-header-group; }
    @unless($f['footer_only']) #pdf-footer { position: fixed; left: 0; right: 0; bottom: -{{ $f['footer'] }}pt; height: {{ $f['footer'] }}pt; } @endunless
    .wm { position: fixed; top: 35%; left: 15%; font-size: 70px; color: rgba(200,0,0,0.18); transform: rotate(-30deg); }
</style></head>
@php(ob_start())
<div id="pdf-footer">
<table class="box">
    <tr>
        <td style="width:62%; padding:0" class="br">
            <table>
                <tr><td class="b sp grey bb" style="font-size:8.5px">@if($company->gstin)GSTIN No.: {{ $company->gstin }}@endif @if($company->pan) &nbsp; PAN : {{ $company->pan }}@endif</td></tr>
                <tr><td class="bb" style="height:{{ empty($qr) ? 30 : 88 }}px">@if(!empty($qr))<div style="float:right; text-align:center; font-size:7px; margin-left:4px"><img src="{{ $qr }}" style="width:76px; height:76px"><br>Scan to pay</div>@endif@if($company->setting('bank_details')){!! nl2br(e($company->setting('bank_details'))) !!}@endif
                    @if($company->setting('upi_id'))<br>UPI : {{ $company->setting('upi_id') }}@endif</td></tr>
                <tr><td style="padding-top:4px; padding-bottom:4px">
                    @if($company->setting('invoice_terms'))
                        <span class="b">Terms &amp; Condition :</span><br>
                        <span class="i" style="font-size:7px">{!! nl2br(e($company->setting('invoice_terms'))) !!}</span>
                    @endif
                </td></tr>
            </table>
        </td>
        <td class="num" style="padding-top:4px">
            For, {{ strtoupper($company->name) }}<br>
            @if($signature)<img src="{{ $signature }}" style="max-height:40px"><br>@else<br><br><br><br>@endif
            <span class="i">(Authorised Signatory)</span>
        </td>
    </tr>
</table>
<div style="height:11pt"></div>
</div>
@php($footerHtml = ob_get_clean())
<body>
@if($f['footer_only'])
{!! $footerHtml !!}
@else
@if($v->isCancelled())<div class="wm">CANCELLED</div>@endif
{!! $footerHtml !!}

<table id="pdf-items" class="items box">
    <thead>
    <tr>
        <td colspan="{{ $cols }}" class="c grey bb" style="border-left:none; padding:5px 4px 3px 4px">
            @if($logo)<img src="{{ $logo }}" style="max-height:34px; float:left">@endif
            <span class="b sp" style="font-size:16px">{{ strtoupper($company->name) }}</span>
        </td>
    </tr>
    <tr>
        <td colspan="{{ $cols }}" class="c bb" style="border-left:none; font-size:8px; padding:3px 4px 7px 4px">
            {{ collect([str_replace(["\r\n", "\n"], ', ', (string) $company->address), $company->city])->filter()->implode(', ') }}@if($company->pincode) - {{ $company->pincode }}@endif
            @if($company->mobile || $company->email)<br>@if($company->mobile)Mobile : {{ $company->mobile }}@endif @if($company->email) &nbsp; E-mail : {{ $company->email }}@endif @endif
        </td>
    </tr>
    <tr>
        <td colspan="{{ $cols }}" class="bb" style="border-left:none; padding:3px 4px">
            <table><tr>
                <td class="b sp" style="padding:0; width:30%">{{ $memo }}</td>
                <td class="b sp c" style="padding:0; font-size:9px">{{ $title }}</td>
                <td class="b sp num" style="padding:0; width:30%">{{ $copyShort }}</td>
            </tr></table>
        </td>
    </tr>
    <tr>
        <td colspan="{{ $cols }}" style="border-left:none; padding:0">
            <table><tr>
                <td style="width:60%; padding:4px">
                    <table>
                        <tr><td class="b" style="padding:0; width:30px">M/s. :</td><td class="b sp" style="padding:0; font-size:8.5px">{{ $v->billing_name ?? 'Cash' }}</td></tr>
                        <tr><td style="padding:0"></td><td style="padding:3px 0 6px 0">{!! nl2br(e($v->billing_address)) !!}@if($v->billing_mobile)<br>Mobile : {{ $v->billing_mobile }}@endif</td></tr>
                    </table>
                    <table style="width:auto">
                        @if($v->placeOfSupply)<tr><td class="b" style="padding:0 4px 0 0">Place of Supply</td><td style="padding:0">: {{ $v->placeOfSupply->gst_code }}-{{ $v->placeOfSupply->name }}</td></tr>@endif
                        @if($v->billing_gstin)<tr><td class="b" style="padding:0 4px 0 0">GSTIN No.</td><td style="padding:0">: {{ $v->billing_gstin }}</td></tr>@endif
                    </table>
                </td>
                <td class="bl grey" style="padding:4px">
                    <table>
                        <tr><td class="b" style="padding:1px 0; width:58px">Invoice No.</td><td class="b" style="padding:1px 0">: &nbsp;{{ $v->voucher_number }}</td></tr>
                        <tr><td class="b" style="padding:1px 0">Date</td><td class="b" style="padding:1px 0">: &nbsp;{{ $v->date->format('d/m/Y') }}</td></tr>
                        @if($v->reference_no)<tr><td style="padding:1px 0">Ref. No.</td><td style="padding:1px 0">: &nbsp;{{ $v->reference_no }}@if($v->reference_date) dt. {{ $v->reference_date->format('d/m/Y') }}@endif</td></tr>@endif
                        @if($v->due_date)<tr><td style="padding:1px 0">Due Date</td><td style="padding:1px 0">: &nbsp;{{ $v->due_date->format('d/m/Y') }}</td></tr>@endif
                    </table>
                </td>
            </tr></table>
        </td>
    </tr>
    <tr class="c b grey sp">
        <td class="bt bb" style="width:24px; border-left:none">SrNo</td>
        <td class="bt bb">Product Name</td>
        <td class="bt bb" style="width:48px">HSN/SAC</td>
        <td class="bt bb" style="width:54px">Qty</td>
        <td class="bt bb" style="width:54px">Rate</td>
        @if($showDiscount)<td class="bt bb" style="width:34px">Disc %</td>@endif
        <td class="bt bb" style="width:36px">GST %</td>
        <td class="bt bb" style="width:70px">Amount</td>
    </tr>
    </thead>
    {{-- dompdf runs the first page past its bottom margin when the item rows come straight after <thead>; this empty group stops that. --}}
    <tbody><tr><td colspan="{{ $cols }}" style="height:0; padding:0; border:none"></td></tr></tbody>
    <tbody>
    @foreach($v->items as $i)
        @php($pname = $i->product?->name)
        <tr>
            <td class="num">{{ $loop->iteration }}</td>
            <td>{{ $pname ?? $i->description }}@if($pname && $i->description && $i->description !== $pname)<br><span style="font-size:90%">{{ $i->description }}</span>@endif</td>
            <td class="c">{{ $i->hsn_sac }}</td>
            <td class="num">{{ $Money::format($i->qty, 3) }}</td>
            <td class="num">{{ $m($i->rate) }}</td>
            @if($showDiscount)<td class="num">{{ $pct($i->discount_pct) }}</td>@endif
            <td class="num">{{ $pct($i->gst_rate) }}</td>
            <td class="num">{{ $m($i->taxable_amount) }}</td>
        </tr>
    @endforeach
    @if($filler > 0)
        <tr class="pdf-filler"><td style="height:{{ $filler }}pt"></td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif<td></td><td></td></tr>
    @endif
    {{-- The totals box is one row, so it never splits across pages; it sits on the footer of the last page. --}}
    <tr id="pdf-end">
        <td colspan="{{ $cols }}" style="padding:0; border-left:none">
            @include('pdf.invoices._einvoice')
            <table class="bt">
                <tr>
                    <td style="width:62%; padding:0" class="br">
                        <table>
                            <tr><td class="bb" style="padding-top:4px; padding-bottom:6px">
                                <span class="b">Total GST :</span> &nbsp;<span class="i">{{ $plainWords($taxTotal) }}</span><br><br>
                                <span class="b">Bill Amount :</span> &nbsp;<span class="i">{{ $plainWords($v->grand_total) }}</span>
                            </td></tr>
                            <tr><td style="height:22px"><span class="b">Note :</span> {{ $v->narration }}</td></tr>
                        </table>
                    </td>
                    <td style="padding:0">
                        <table>
                            <tr class="grey b"><td class="bb">Sub Total</td><td class="bb"></td><td class="bb num">{{ $m($v->taxable_total) }}</td></tr>
                            <tr><td class="b" style="padding-top:4px">Taxable Amount</td><td></td><td class="b num" style="padding-top:4px">{{ $m($v->taxable_total) }}</td></tr>
                            @foreach($byRate as $r)
                                @continue($r['rate']->isZero())
                                @if($inter)
                                    <tr><td style="padding:0 4px">Integrated Tax</td><td class="num" style="padding:0 4px">{{ $pct($r['rate']) }}%</td><td class="num" style="padding:0 4px">{{ $m($r['igst']) }}</td></tr>
                                @else
                                    <tr><td style="padding:0 4px">Central Tax</td><td class="num" style="padding:0 4px">{{ $pct($r['rate']->dividedBy(2, 4)) }}%</td><td class="num" style="padding:0 4px">{{ $m($r['cgst']) }}</td></tr>
                                    <tr><td style="padding:0 4px">State/UT Tax</td><td class="num" style="padding:0 4px">{{ $pct($r['rate']->dividedBy(2, 4)) }}%</td><td class="num" style="padding:0 4px">{{ $m($r['sgst']) }}</td></tr>
                                @endif
                            @endforeach
                            @foreach($charges as $ch)
                                <tr><td style="padding:0 4px" colspan="2">{{ $ch->description ?? $ch->ledger?->name }}</td><td class="num" style="padding:0 4px">{{ $m($ch->line_total) }}</td></tr>
                            @endforeach
                            <tr><td style="padding:0 4px 4px 4px">Round Off</td><td></td><td class="num" style="padding:0 4px 4px 4px">{{ $m($v->round_off) }}</td></tr>
                            <tr class="grey"><td class="b bt" style="font-size:9px; padding:4px">Grand Total</td><td class="bt"></td><td class="b bt num" style="font-size:9.5px; padding:4px">{{ $m($v->grand_total) }}</td></tr>
                        </table>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    </tbody>
</table>
@endif
</body></html>
