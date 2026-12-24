{{-- Page footer: the same on every page, fixed to the bottom (T-214). FixedPagePdf writes "Page X of Y" and
     "Continued on next page" on its last line. --}}
<div id="pdf-footer">
<table class="b">
    <tr>
        <td style="width:60%{{ empty($qr) ? '' : '; height:88px' }}">
            @if(!empty($qr))<div style="float:right; text-align:center; font-size:7px; margin-left:4px"><img src="{{ $qr }}" style="width:68px; height:68px"><br>Scan to pay</div>@endif
            @if($company->setting('bank_details'))<b>Bank Details:</b> {!! nl2br(e($company->setting('bank_details'))) !!}<br>@endif
            @if($company->setting('upi_id'))<b>UPI:</b> {{ $company->setting('upi_id') }}<br>@endif
            @if($v->voucher_type->value === 'sales' && $company->setting('invoice_terms'))<b>Terms &amp; Conditions:</b><br>{!! nl2br(e($company->setting('invoice_terms'))) !!}@endif
        </td>
        <td class="c" style="height:60px">
            For <b>{{ $company->name }}</b><br>
            @if($signature)<img src="{{ $signature }}" style="max-height:40px"><br>@else<br><br><br>@endif
            Authorised Signatory @if($company->setting('signatory'))<br>({{ $company->setting('signatory') }})@endif
        </td>
    </tr>
</table>
<div class="muted" style="height:11pt; padding-top:2pt">This is a computer generated document.</div>
</div>
