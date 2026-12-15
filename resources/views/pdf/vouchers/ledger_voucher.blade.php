<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('pdf.invoices._styles')</head>
<body>
@if($v->isCancelled())<div class="wm" style="font-size:45px">CANCELLED</div>@endif
<table class="b">
    <tr><td class="c" colspan="2">
        <div class="h">{{ $company->name }}</div>
        {{ $company->address }}@if($company->city), {{ $company->city }}@endif @if($company->gstin) · GSTIN {{ $company->gstin }}@endif
        <br><span class="title">{{ $title }}</span>
    </td></tr>
    <tr>
        <td>No: <b>{{ $v->voucher_number }}</b></td>
        <td class="num">Date: <b>{{ $v->date->format('d-m-Y') }}</b></td>
    </tr>
</table>
<table class="b" style="margin-top:-0.6px">
    <tr style="background:#eee"><th>Particulars</th>@if($v->voucher_type->value === 'journal')<th class="num">Debit</th><th class="num">Credit</th>@else<th class="num">Amount</th>@endif</tr>
    @foreach($v->items as $i)
        <tr>
            <td>{{ $i->ledger?->name }} @if($i->narration)<br><span class="muted">{{ $i->narration }}</span>@endif
                @if(!empty($i->allocations))<br><span class="muted">@foreach($i->allocations as $a){{ str_replace('_', ' ', ucfirst($a['type'])) }}: {{ $m($a['amount']) }}@if(!$loop->last), @endif @endforeach</span>@endif
            </td>
            @if($v->voucher_type->value === 'journal')
                <td class="num">{{ $i->dr_cr === 'dr' ? $m($i->line_total) : '' }}</td><td class="num">{{ $i->dr_cr === 'cr' ? $m($i->line_total) : '' }}</td>
            @else
                <td class="num">{{ $m($i->line_total) }}</td>
            @endif
        </tr>
    @endforeach
    <tr>
        <td><b>{{ $v->voucher_type->value === 'receipt' ? 'Received in' : ($v->voucher_type->value === 'payment' ? 'Paid from' : 'Total') }}</b>
            @if($v->cashBankLedger) {{ $v->cashBankLedger->name }}@endif
            @if($v->payment_mode) · {{ $v->payment_mode->label() }}@endif
            @if($v->reference_no) · Ref/UTR: {{ $v->reference_no }}@endif
            @if($v->cheque_no) · Cheque {{ $v->cheque_no }} @if($v->cheque_date) dt. {{ $v->cheque_date->format('d-m-Y') }}@endif @endif
        </td>
        @if($v->voucher_type->value === 'journal')<td class="num"><b>{{ $m($v->grand_total) }}</b></td><td class="num"><b>{{ $m($v->grand_total) }}</b></td>@else<td class="num"><b>₹ {{ $m($v->grand_total) }}</b></td>@endif
    </tr>
</table>
<table class="b" style="margin-top:-0.6px">
    <tr><td>Amount in words: <b>{{ $words }}</b>@if($v->narration)<br>Narration: {{ $v->narration }}@endif</td></tr>
    <tr><td style="height:45px">
        <table><tr><td>Receiver's Signature</td><td class="num">For {{ $company->name }}<br>@if($signature)<img src="{{ $signature }}" style="max-height:30px"><br>@else<br><br>@endif Authorised Signatory</td></tr></table>
    </td></tr>
</table>
</body></html>
