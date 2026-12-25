<table class="b" style="margin-top:-0.6px">
    <tr>
        <td style="width:50%">
            <span class="muted">{{ match (true) { ! $v->voucher_type->isSalesSide() => 'Supplier', $v->voucher_type->value === 'delivery_challan' => 'Deliver To', default => 'Bill To' } }}</span><br>
            <b>{{ $v->billing_name ?? 'Cash' }}</b><br>
            {!! nl2br(e($v->billing_address)) !!}
            @if($v->party?->state)<br>State: {{ $v->party->state->name }} ({{ $v->party->state->gst_code }})@endif
            @if($v->billing_gstin)<br>GSTIN: <b>{{ $v->billing_gstin }}</b>@endif
            @if($v->billing_mobile)<br>Mobile: {{ $v->billing_mobile }}@endif
        </td>
        <td>
            <table>
                <tr><td class="muted">{{ match ($v->voucher_type->value) { 'sales' => 'Invoice No', 'delivery_challan', 'purchase_challan' => 'Challan No', 'proforma' => 'Proforma No', default => 'Voucher No' } }}</td><td><b>{{ $v->voucher_number }}</b></td></tr>
                <tr><td class="muted">Date</td><td>{{ $v->date->format('d-m-Y') }}</td></tr>
                @if($v->reference_no)<tr><td class="muted">{{ in_array($v->voucher_type->value, ['purchase', 'gst_expense', 'asset_purchase']) ? 'Supplier Bill' : 'Reference' }}</td><td>{{ $v->reference_no }} @if($v->reference_date) dt. {{ $v->reference_date->format('d-m-Y') }} @endif</td></tr>@endif
                @if($v->originalVoucher)<tr><td class="muted">Against</td><td>{{ $v->originalVoucher->voucher_number }} dt. {{ $v->originalVoucher->date->format('d-m-Y') }}</td></tr>@endif
                @if($v->sources->isNotEmpty())<tr><td class="muted">Challan / Proforma</td><td>{{ $v->sources->pluck('voucher_number')->implode(', ') }}</td></tr>@endif
                @if($v->reason)<tr><td class="muted">Reason</td><td>{{ $v->reason }}</td></tr>@endif
                @if($v->placeOfSupply)<tr><td class="muted">Place of Supply</td><td>{{ $v->placeOfSupply->name }} ({{ $v->placeOfSupply->gst_code }})</td></tr>@endif
                <tr><td class="muted">Reverse Charge</td><td>{{ $v->reverse_charge ? 'Yes' : 'No' }}</td></tr>
                @if($v->due_date)<tr><td class="muted">Due Date</td><td>{{ $v->due_date->format('d-m-Y') }}</td></tr>@endif
                @if($v->payment_terms)<tr><td class="muted">Terms</td><td>{{ $v->payment_terms }}</td></tr>@endif
            </table>
        </td>
    </tr>
</table>
