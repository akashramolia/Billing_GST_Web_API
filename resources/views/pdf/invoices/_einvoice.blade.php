{{-- IRN and signed QR code of the e-invoice, and the e-way bill number, above the totals (module 28). --}}
@if(($v->eInvoice && $v->eInvoice->status === 'active') || $v->ewayBill?->number)
<table style="border:0.7px solid #444; margin-top:-0.6px">
    <tr>
        <td style="padding:4px; vertical-align:middle; border:none">
            @if($v->eInvoice && $v->eInvoice->status === 'active')
                <b>IRN:</b> {{ substr($v->eInvoice->irn, 0, 32) }}<br>{{ substr($v->eInvoice->irn, 32) }}<br>
                @if($v->eInvoice->ack_no)<b>Ack No:</b> {{ $v->eInvoice->ack_no }} &nbsp; @endif<b>Ack Date:</b> {{ $v->eInvoice->ack_at->format('d-m-Y H:i') }}<br>
            @endif
            @if($v->ewayBill?->number)<b>E-way Bill No:</b> {{ $v->ewayBill->number }} dt. {{ $v->ewayBill->generated_at?->format('d-m-Y H:i') }}@if($v->ewayBill->vehicle_no) &nbsp; <b>Vehicle:</b> {{ $v->ewayBill->vehicle_no }}@endif @endif
        </td>
        @if($irnQr)<td style="width:138px; padding:2px; text-align:right; border:none"><img src="{{ $irnQr }}" style="width:132px; height:132px"></td>@endif
    </tr>
</table>
@endif
