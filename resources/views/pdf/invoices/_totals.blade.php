@php($inter = $v->is_interstate)
<table class="b" style="margin-top:-0.6px">
    <tr>
        <td style="width:60%">
            <b>Amount in words:</b> {{ $words }}<br><br>
            @if(count($hsn) && $v->voucher_type->hasItems() && $company->setting('show_hsn'))
                <table class="b" style="font-size:7.5px">
                    <tr style="background:#f3f3f3"><th>HSN/SAC</th><th class="num">Rate</th><th class="num">Taxable</th>@if($inter)<th class="num">IGST</th>@else<th class="num">CGST</th><th class="num">SGST</th>@endif</tr>
                    @foreach($hsn as $h)
                        <tr><td>{{ $h['hsn'] }}</td><td class="num">{{ rtrim(rtrim($h['rate'], '0'), '.') }}%</td><td class="num">{{ $m($h['taxable']) }}</td>@if($inter)<td class="num">{{ $m($h['igst']) }}</td>@else<td class="num">{{ $m($h['cgst']) }}</td><td class="num">{{ $m($h['sgst']) }}</td>@endif</tr>
                    @endforeach
                </table>
            @endif
        </td>
        <td>
            <table>
                <tr><td>Taxable Value</td><td class="num">{{ $m($v->taxable_total) }}</td></tr>
                @if($inter)
                    <tr><td>IGST</td><td class="num">{{ $m($v->igst_total) }}</td></tr>
                @else
                    <tr><td>CGST</td><td class="num">{{ $m($v->cgst_total) }}</td></tr>
                    <tr><td>SGST</td><td class="num">{{ $m($v->sgst_total) }}</td></tr>
                @endif
                <tr><td>Round Off</td><td class="num">{{ $m($v->round_off) }}</td></tr>
                <tr><td style="font-size:11px"><b>Grand Total</b></td><td class="num" style="font-size:11px"><b>₹ {{ $m($v->grand_total) }}</b></td></tr>
            </table>
        </td>
    </tr>
    <tr>
        <td>
            @if(!empty($qr) && $v->voucher_type->value === 'sales')<div style="float:right; text-align:center; font-size:7px; margin-left:4px"><img src="{{ $qr }}" style="width:68px; height:68px"><br>Scan to pay</div>@endif
            @if($company->setting('bank_details'))<b>Bank Details:</b> {!! nl2br(e($company->setting('bank_details'))) !!}<br>@endif
            @if($company->setting('upi_id'))<b>UPI:</b> {{ $company->setting('upi_id') }}<br>@endif
            @if($v->voucher_type->value === 'sales' && $company->setting('invoice_terms'))<b>Terms &amp; Conditions:</b><br>{!! nl2br(e($company->setting('invoice_terms'))) !!}@endif
            @if($v->narration)<br><b>Narration:</b> {{ $v->narration }}@endif
        </td>
        <td class="c" style="height:60px">
            For <b>{{ $company->name }}</b><br>
            @if($signature)<img src="{{ $signature }}" style="max-height:40px"><br>@else<br><br><br>@endif
            Authorised Signatory @if($company->setting('signatory'))<br>({{ $company->setting('signatory') }})@endif
        </td>
    </tr>
</table>
<div class="muted c" style="margin-top:4px">This is a computer generated document.</div>
