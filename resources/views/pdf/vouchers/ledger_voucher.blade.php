<!DOCTYPE html>
<html><head><meta charset="utf-8">
@php($type = $v->voucher_type->value)
@php($journal = in_array($type, ['journal', 'contra'], true))
@php($stock = $type === 'stock_journal')
@php($cols = $stock ? 4 : ($journal ? 3 : 2))
@php($partyLabel = $type === 'receipt' ? 'Received from' : ($type === 'payment' ? 'Paid to' : null))
@php($accountLabel = $type === 'receipt' ? 'Received in' : ($type === 'payment' ? 'Paid from' : null))
@php($parties = $v->items->map(fn ($i) => $i->ledger?->name)->filter()->unique()->values())
<style>
    @page { margin: 22px 26px 34px; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 9px; color: #1e293b; margin: 0; }
    table { border-collapse: collapse; }
    .hdr { width: 100%; border-bottom: 2px solid #1B27C1; }
    .hdr td { vertical-align: bottom; padding: 0 0 6px; }
    .logo { max-height: 38px; max-width: 100px; margin-right: 8px; }
    .co { font-size: 14px; font-weight: bold; color: #0B1460; }
    .ad { color: #64748b; font-size: 7.5px; margin-top: 2px; line-height: 1.35; }
    .rt { text-align: right; }
    .tt { font-size: 14px; font-weight: bold; color: #1B27C1; letter-spacing: 1px; }
    .meta { font-size: 8.5px; color: #334155; margin-top: 2px; }
    .top { width: 100%; margin-top: 10px; }
    .top td { vertical-align: top; }
    .lbl { font-size: 7px; color: #64748b; text-transform: uppercase; letter-spacing: .4px; }
    .party { font-size: 12px; font-weight: bold; color: #0B1460; margin-top: 2px; }
    .amt { border: 1px solid #c7ccff; border-left: 3px solid #1B27C1; background: #F5F6FF; padding: 6px 10px; text-align: right; }
    .amt .v { font-size: 15px; font-weight: bold; color: #0B1460; margin-top: 2px; }
    table.d { width: 100%; margin-top: 10px; }
    table.d thead { display: table-header-group; }
    table.d th.ph { border-bottom: none; color: inherit; font-size: inherit; text-transform: none; letter-spacing: 0; padding: 0 0 10px; font-weight: normal; }
    table.d th { border-bottom: 1.2px solid #1B27C1; color: #1B27C1; font-size: 7.3px; text-transform: uppercase; letter-spacing: .3px; padding: 4px 5px; text-align: left; }
    table.d td { padding: 5px 5px; border-bottom: 0.5px solid #e5e8f0; vertical-align: top; }
    table.d .n { text-align: right; white-space: nowrap; }
    table.d tr.tot td { font-weight: bold; color: #0B1460; background: #F5F6FB; border-top: 1px solid #1B27C1; border-bottom: 1px solid #1B27C1; }
    .muted { color: #64748b; font-size: 7.8px; }
    .info { width: 100%; margin-top: 8px; }
    .info td { padding: 2px 0; vertical-align: top; }
    .info .k { color: #64748b; width: 90px; }
    .words { margin-top: 6px; padding: 5px 8px; background: #F5F6FB; border-left: 2.5px solid #EA8B0F; }
    .sig { width: 100%; margin-top: 22px; font-size: 8px; color: #334155; }
    .sig td { vertical-align: bottom; }
    .wm { position: fixed; top: 35%; left: 18%; font-size: 48px; color: rgba(220, 38, 38, .15); transform: rotate(-20deg); font-weight: bold; }
</style>
</head>
<body>
@if($v->isCancelled())<div class="wm">CANCELLED</div>@endif
{{-- Company, voucher number and party block: repeated at the top of every page with the column titles (T-214). --}}
@php(ob_start())
<table class="hdr"><tr>
    <td>
        @if ($logo)<img src="{{ $logo }}" class="logo" style="float:left">@endif
        <div class="co">{{ $company->name }}</div>
        <div class="ad">
            @if ($address !== ''){{ $address }}<br>@endif
            @if ($company->gstin)GSTIN {{ $company->gstin }}@endif
            @if ($company->mobile) · Ph {{ $company->mobile }}@endif
        </div>
    </td>
    <td class="rt">
        <div class="tt">{{ $title }}</div>
        <div class="meta">No. <b>{{ $v->voucher_number }}</b> · Date <b>{{ $v->date->format('d-m-Y') }}</b></div>
    </td>
</tr></table>

<table class="top"><tr>
    <td style="width:62%">
        @if ($partyLabel && $parties->isNotEmpty())
            <div class="lbl">{{ $partyLabel }}</div>
            <div class="party">{{ $parties->implode(', ') }}</div>
        @endif
        <table class="info">
            @if ($accountLabel && $v->cashBankLedger)<tr><td class="k">{{ $accountLabel }}</td><td><b>{{ $v->cashBankLedger->name }}</b></td></tr>@endif
            @if ($stock && $v->reason)<tr><td class="k">Reason</td><td><b>{{ $v->reason }}</b></td></tr>@endif
            @if ($v->payment_mode)<tr><td class="k">Mode</td><td>{{ $v->payment_mode->label() }}</td></tr>@endif
            @if ($v->reference_no)<tr><td class="k">Ref / UTR</td><td>{{ $v->reference_no }}</td></tr>@endif
            @if ($v->cheque_no)<tr><td class="k">Cheque</td><td>{{ $v->cheque_no }}@if($v->cheque_date) dt. {{ $v->cheque_date->format('d-m-Y') }}@endif</td></tr>@endif
        </table>
    </td>
    <td style="width:38%">
        <div class="amt">
            <div class="lbl">{{ $stock ? 'Stock value' : 'Amount' }}</div>
            <div class="v">₹ {{ $m($v->grand_total) }}</div>
        </div>
    </td>
</tr></table>
@php($pageHeader = ob_get_clean())

<table class="d" style="margin-top:0">
    <thead>
    <tr><th class="ph" colspan="{{ $cols }}">{!! $pageHeader !!}</th></tr>
    <tr><th>Particulars</th>@if($stock)<th class="n">In</th><th class="n">Out</th><th class="n">Value (₹)</th>@elseif($journal)<th class="n">Debit</th><th class="n">Credit</th>@else<th class="n">Amount (₹)</th>@endif</tr>
    </thead>
    {{-- dompdf runs the first page past its bottom margin when rows come straight after a repeated <thead>; this empty group stops that. --}}
    <tbody><tr><td colspan="{{ $cols }}" style="height:0; padding:0; border:none"></td></tr></tbody>
    <tbody>
    @foreach($v->items as $i)
        <tr>
            <td>
                <b>{{ $stock ? $i->product?->name : $i->ledger?->name }}</b>
                @if(!empty($i->allocations))
                    <br><span class="muted">@foreach($i->allocations as $a){{ $a['type'] === 'against' ? 'Against '.($billNos[$a['bill_reference_id'] ?? 0] ?? 'bill') : ($a['type'] === 'advance' ? 'Advance' : 'On account') }}: {{ $m($a['amount']) }}@if(!$loop->last) · @endif @endforeach</span>
                @endif
                @if($i->narration)<br><span class="muted">{{ $i->narration }}</span>@endif
            </td>
            @if($stock)
                @php($q = rtrim(rtrim((string) $i->qty, '0'), '.').' '.$i->unit?->code)
                <td class="n">{{ $i->dr_cr === 'dr' ? $q : '' }}</td><td class="n">{{ $i->dr_cr === 'cr' ? $q : '' }}</td><td class="n">{{ $m($i->line_total) }}</td>
            @elseif($journal)
                <td class="n">{{ $i->dr_cr === 'dr' ? $m($i->line_total) : '' }}</td><td class="n">{{ $i->dr_cr === 'cr' ? $m($i->line_total) : '' }}</td>
            @else
                <td class="n">{{ $m($i->line_total) }}</td>
            @endif
        </tr>
    @endforeach
    <tr class="tot">
        <td>Total</td>
        @if($stock)<td></td><td></td><td class="n">{{ $m($v->grand_total) }}</td>@elseif($journal)<td class="n">{{ $m($v->grand_total) }}</td><td class="n">{{ $m($v->grand_total) }}</td>@else<td class="n">₹ {{ $m($v->grand_total) }}</td>@endif
    </tr>
    </tbody>
</table>

@unless($stock)<div class="words">Amount in words: <b>{{ $words }}</b></div>@endunless
@if($v->narration)<div style="margin-top:5px"><span class="muted">Narration:</span> {{ $v->narration }}</div>@endif

<table class="sig"><tr>
    <td>{{ $type === 'payment' ? "Receiver's signature" : '' }}</td>
    <td class="rt">For {{ $company->name }}<br>@if($signature)<img src="{{ $signature }}" style="max-height:30px"><br>@else<br><br>@endif Authorised signatory</td>
</tr></table>
</body></html>
