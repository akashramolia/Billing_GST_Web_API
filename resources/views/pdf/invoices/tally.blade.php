{{-- Tally format: laid out like a TallyPrime "Tax Invoice" print (module 19). --}}
@php
    $inter = $v->is_interstate;
    $qtyFmt = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
    $units = $v->items->map(fn ($i) => $i->unit?->code)->filter()->unique();
    $totalQty = \App\Support\Money::sum($v->items->map(fn ($i) => $i->qty));
    $taxTotal = \App\Support\Money::sum([$v->cgst_total, $v->sgst_total, $v->igst_total]);
    $round = \App\Support\Money::of($v->round_off);
    $modeTerms = $v->payment_terms ?: ($v->credit_days ? $v->credit_days.' Days' : $v->payment_mode?->label());
    $docTitle = ucwords(strtolower($title));
    $cols = $showDiscount ? 8 : 7;
    // Header and footer repeat on every page (T-214): the header is the item table's <thead>, the footer is fixed
    // to the page bottom, and FixedPagePdf works out the empty item rows that bring the totals down onto it.
    $f = ($frame ?? []) + ['footer' => 0, 'filler' => 0, 'footer_only' => false];
    $filler = (float) $f['filler'];
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8">
<style>
    @page { margin: 16.5pt 22.5pt {{ 18 + $f['footer'] }}pt 22.5pt; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 8px; color: #000; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 1.5px 3px; vertical-align: top; }
    .box { border: 0.7px solid #000; }
    .bl { border-left: 0.7px solid #000; }
    .br { border-right: 0.7px solid #000; }
    .bt { border-top: 0.7px solid #000; }
    .bb { border-bottom: 0.7px solid #000; }
    .num { text-align: right; }
    .c { text-align: center; }
    .lbl { font-size: 7px; }
    .b { font-weight: bold; }
    .i { font-style: italic; }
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
<table style="border:0.7px solid #000">
    <tr>
        <td style="width:50%; padding-top:4px{{ empty($qr) ? '' : '; height:88px' }}">
            @if(!empty($qr))<div style="float:right; text-align:center; font-size:7px; margin-left:4px"><img src="{{ $qr }}" style="width:76px; height:76px"><br>Scan to pay</div>@endif
            @if($company->setting('bank_details'))
                <span class="lbl">Company’s Bank Details</span><br>{!! nl2br(e($company->setting('bank_details'))) !!}<br><br>
            @endif
            <span style="text-decoration:underline">Declaration</span><br>
            @if($company->setting('invoice_terms'))
                {!! nl2br(e($company->setting('invoice_terms'))) !!}
            @else
                We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.
            @endif
        </td>
        <td class="bl num" style="height:62px">
            <span class="b">for {{ $company->name }}</span><br>
            @if($signature)<img src="{{ $signature }}" style="max-height:38px"><br>@else<br><br><br>@endif
            Authorised Signatory @if($company->setting('signatory'))<br>({{ $company->setting('signatory') }})@endif
        </td>
    </tr>
</table>
<div style="height:11pt; padding-top:2pt; font-size:7px">This is a Computer Generated Invoice</div>
</div>
@php($footerHtml = ob_get_clean())
<body>
@if($f['footer_only'])
{!! $footerHtml !!}
@else
@if($v->isCancelled())<div class="wm">CANCELLED</div>@endif
{!! $footerHtml !!}

<table id="pdf-items" class="items" style="border:0.7px solid #000">
    <thead>
    <tr>
        <td colspan="{{ $cols }}" style="border:none; padding:0">
            <table>
                <tr>
                    <td class="c b" style="font-size:11px; padding:0 0 2px 0; border:none; position:relative">{{ $docTitle }}
                        <span style="float:right; font-size:6.5px; font-weight:normal; font-style:italic">({{ strtoupper($copy) }})</span></td>
                </tr>
            </table>
        </td>
    </tr>
    <tr>
        <td colspan="{{ $cols }}" style="padding:0; border-left:none">
            <table>
                <tr>
                    <td style="width:52%; padding:0" class="br">
                        <table>
                            <tr><td class="bb" style="padding:2px 3px 3px 3px">
                                <span class="b" style="font-size:9px">{{ $company->name }}</span><br>
                                {!! nl2br(e($company->address)) !!}@if($company->city)<br>{{ $company->city }}@endif @if($company->pincode) - {{ $company->pincode }}@endif
                                @if($company->gstin)<br>GSTIN/UIN: {{ $company->gstin }}@endif
                                @if($company->state)<br>State Name : {{ $company->state->name }}, Code : {{ $company->state->gst_code }}@endif
                                @if($company->mobile)<br>Contact : {{ $company->mobile }}@endif
                                @if($company->email)<br>E-Mail : {{ $company->email }}@endif
                            </td></tr>
                            <tr><td style="padding:2px 3px 3px 3px">
                                <span class="lbl">Buyer (Bill to)</span><br>
                                <span class="b" style="font-size:8.5px">{{ $v->billing_name ?? 'Cash' }}</span><br>
                                @if($v->billing_address){!! nl2br(e($v->billing_address)) !!}<br>@endif
                                <table style="width:auto">
                                    @if($v->billing_gstin)<tr><td style="padding:0 10px 0 0">GSTIN/UIN</td><td style="padding:0">: {{ $v->billing_gstin }}</td></tr>@endif
                                    @if($v->party?->state)<tr><td style="padding:0 10px 0 0">State Name</td><td style="padding:0">: {{ $v->party->state->name }}, Code : {{ $v->party->state->gst_code }}</td></tr>@endif
                                    @if($v->placeOfSupply && $v->placeOfSupply->id !== $v->party?->state?->id)<tr><td style="padding:0 10px 0 0">Place of Supply</td><td style="padding:0">: {{ $v->placeOfSupply->name }}</td></tr>@endif
                                    @if($v->billing_mobile)<tr><td style="padding:0 10px 0 0">Contact</td><td style="padding:0">: {{ $v->billing_mobile }}</td></tr>@endif
                                </table>
                            </td></tr>
                        </table>
                    </td>
                    <td style="padding:0">
                        <table>
                            <tr>
                                <td class="br bb" style="width:50%; height:24px"><span class="lbl">Invoice No.</span><br><span class="b">{{ $v->voucher_number }}</span></td>
                                <td class="bb"><span class="lbl">Dated</span><br><span class="b">{{ $v->date->format('d-M-y') }}</span></td>
                            </tr>
                            <tr>
                                <td class="br bb" style="height:24px">@if($v->due_date)<span class="lbl">Due Date</span><br>{{ $v->due_date->format('d-M-y') }}@endif</td>
                                <td class="bb"><span class="lbl">Mode/Terms of Payment</span><br>{{ $modeTerms }}</td>
                            </tr>
                            <tr>
                                <td class="br bb" style="height:24px"><span class="lbl">Reference No. &amp; Date.</span><br>{{ $v->reference_no }}@if($v->reference_date) dt. {{ $v->reference_date->format('d-M-y') }}@endif</td>
                                <td class="bb"><span class="lbl">Other References</span><br></td>
                            </tr>
                            <tr>
                                <td class="br bb" style="height:24px"><span class="lbl">Buyer’s Order No.</span><br></td>
                                <td class="bb"><span class="lbl">Dated</span><br></td>
                            </tr>
                            <tr>
                                <td colspan="2" style="height:40px"><span class="lbl">Terms of Delivery</span><br></td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    <tr class="c">
        <td class="bt bb" style="width:18px; border-left:none">Sl<br>No.</td>
        <td class="bt bb">Description of Goods</td>
        <td class="bt bb" style="width:52px">HSN/SAC</td>
        <td class="bt bb" style="width:58px">Quantity</td>
        <td class="bt bb" style="width:52px">Rate</td>
        <td class="bt bb" style="width:24px">per</td>
        @if($showDiscount)<td class="bt bb" style="width:30px">Disc. %</td>@endif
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
            <td><span class="b">{{ $pname ?? $i->description }}</span>
                @if($pname && $i->description && $i->description !== $pname)<br><span class="i" style="padding-left:10px">{{ $i->description }}</span>@endif</td>
            <td>{{ $i->hsn_sac }}</td>
            <td class="num b">{{ $qtyFmt($i->qty) }} {{ $i->unit?->code }}</td>
            <td class="num">{{ $m($i->rate) }}</td>
            <td>{{ $i->unit?->code }}</td>
            @if($showDiscount)<td class="num">{{ \App\Support\Money::of($i->discount_pct)->isPositive() ? $qtyFmt($i->discount_pct).' %' : '' }}</td>@endif
            <td class="num b">{{ $m($i->taxable_amount) }}</td>
        </tr>
    @endforeach
    <tr>
        <td></td><td></td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif
        <td class="num bt">{{ $m($v->taxable_total) }}</td>
    </tr>
    @if($inter)
        <tr><td></td><td class="num b i">IGST A/c</td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif<td class="num b">{{ $m($v->igst_total) }}</td></tr>
    @else
        <tr><td></td><td class="num b i">CGST A/c</td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif<td class="num b">{{ $m($v->cgst_total) }}</td></tr>
        <tr><td></td><td class="num b i">SGST A/c</td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif<td class="num b">{{ $m($v->sgst_total) }}</td></tr>
    @endif
    @foreach($charges as $ch)
        <tr><td></td><td class="num b i">{{ $ch->description ?? $ch->ledger?->name }}</td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif<td class="num b">{{ $m($ch->line_total) }}</td></tr>
    @endforeach
    @if(! $round->isZero())
        <tr>
            <td></td>
            <td><span class="i">{{ $round->isNegative() ? 'Less :' : 'Add :' }}</span><span class="b i" style="float:right">Round Off</span></td>
            <td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif
            <td class="num b">{{ $round->isNegative() ? '(-)'.$m($round->abs()) : $m($round) }}</td>
        </tr>
    @endif
    @if($filler > 0)
        <tr class="pdf-filler"><td style="height:{{ $filler }}pt"></td><td></td><td></td><td></td><td></td><td></td>@if($showDiscount)<td></td>@endif<td></td></tr>
    @endif
    {{-- The Total row and everything under it are one row, so they never split across pages; on the last page it sits on the footer. --}}
    <tr id="pdf-end">
        <td colspan="{{ $cols }}" style="padding:0; border-left:none">
            @include('pdf.invoices._einvoice')
            <table class="bt">
                <tr>
                    <td style="width:18px"></td>
                    <td class="bl num">Total</td>
                    <td class="bl" style="width:52px"></td>
                    <td class="bl num b" style="width:58px">{{ $qtyFmt($totalQty) }}@if($units->count() === 1) {{ $units->first() }}@endif</td>
                    <td class="bl" style="width:52px"></td><td class="bl" style="width:24px"></td>@if($showDiscount)<td class="bl" style="width:30px"></td>@endif
                    <td class="bl num b" style="width:70px; font-size:9.5px">₹ {{ $m($v->grand_total) }}</td>
                </tr>
            </table>
            <table class="bt">
                <tr><td style="padding-bottom:0"><span class="lbl">Amount Chargeable (in words)</span><span class="i" style="float:right">E. &amp; O.E</span></td></tr>
                <tr><td class="b" style="font-size:8.5px; padding-bottom:3px">Indian {{ $words }}</td></tr>
            </table>

            <table class="bt" style="font-size:7.5px">
                <tr class="c">
                    <td class="br bb" rowspan="2" style="vertical-align:middle">HSN/SAC</td>
                    <td class="br bb" rowspan="2" style="width:70px; vertical-align:middle">Taxable<br>Value</td>
                    @if($inter)
                        <td class="br bb" colspan="2">Integrated Tax</td>
                    @else
                        <td class="br bb" colspan="2">CGST</td>
                        <td class="br bb" colspan="2">SGST/UTGST</td>
                    @endif
                    <td class="bb" rowspan="2" style="width:70px; vertical-align:middle">Total<br>Tax Amount</td>
                </tr>
                <tr class="c">
                    @foreach($inter ? [1] : [1, 2] as $_)
                        <td class="br bb" style="width:32px">Rate</td><td class="br bb" style="width:62px">Amount</td>
                    @endforeach
                </tr>
                @foreach($hsn as $h)
                    @php($rate = \App\Support\Money::of($h['rate']))
                    <tr>
                        <td class="br">{{ $h['hsn'] }}</td>
                        <td class="br num">{{ $m($h['taxable']) }}</td>
                        @if($inter)
                            <td class="br num">{{ $qtyFmt($rate) }}%</td><td class="br num">{{ $m($h['igst']) }}</td>
                            <td class="num">{{ $m($h['igst']) }}</td>
                        @else
                            <td class="br num">{{ $qtyFmt($rate->dividedBy(2, 4)) }}%</td><td class="br num">{{ $m($h['cgst']) }}</td>
                            <td class="br num">{{ $qtyFmt($rate->dividedBy(2, 4)) }}%</td><td class="br num">{{ $m($h['sgst']) }}</td>
                            <td class="num">{{ $m($h['cgst']->plus($h['sgst'])) }}</td>
                        @endif
                    </tr>
                @endforeach
                <tr class="b">
                    <td class="br bt num">Total</td>
                    <td class="br bt num">{{ $m($v->taxable_total) }}</td>
                    @if($inter)
                        <td class="br bt"></td><td class="br bt num">{{ $m($v->igst_total) }}</td>
                    @else
                        <td class="br bt"></td><td class="br bt num">{{ $m($v->cgst_total) }}</td>
                        <td class="br bt"></td><td class="br bt num">{{ $m($v->sgst_total) }}</td>
                    @endif
                    <td class="bt num">{{ $m($taxTotal) }}</td>
                </tr>
            </table>

            <table class="bt">
                <tr>
                    <td style="width:115px; padding-top:5px">Tax Amount (in words) :</td>
                    <td class="b" style="padding-top:5px; font-size:8.5px">Indian {{ \App\Support\Money::inWords($taxTotal) }}</td>
                </tr>
                @if($company->pan)
                    <tr><td style="padding-top:5px">Company’s PAN</td><td class="b" style="padding-top:5px">: {{ $company->pan }}</td></tr>
                @endif
                @if($v->narration)
                    <tr><td style="padding-top:3px">Remarks :</td><td style="padding-top:3px">{{ $v->narration }}</td></tr>
                @endif
            </table>
        </td>
    </tr>
    </tbody>
</table>
@endif
</body></html>
