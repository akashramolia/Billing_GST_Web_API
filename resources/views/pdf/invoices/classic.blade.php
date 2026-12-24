@php($f = ($frame ?? []) + ['footer' => 0, 'filler' => 0, 'footer_only' => false])
<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('pdf.invoices._styles')</head>
<body>
@if($f['footer_only'])
@include('pdf.invoices._footer')
@else
@if($v->isCancelled())<div class="wm">CANCELLED</div>@endif
@include('pdf.invoices._footer')
@php(ob_start())
<table class="b">
    <tr>
        <td colspan="2" class="c">
            <span class="title">{{ $title }}</span><br><span class="muted">{{ $copy }}</span>
        </td>
    </tr>
    <tr>
        <td style="width:70px; border-right:none">@if($logo)<img src="{{ $logo }}" style="max-width:65px; max-height:60px">@endif</td>
        <td style="border-left:none">
            <div class="h">{{ $company->name }}</div>
            {!! nl2br(e($company->address)) !!}@if($company->city), {{ $company->city }}@endif @if($company->pincode) - {{ $company->pincode }}@endif<br>
            State: {{ $company->state?->name }} ({{ $company->state?->gst_code }})
            @if($company->gstin) &nbsp;|&nbsp; GSTIN: <b>{{ $company->gstin }}</b>@endif
            @if($company->pan) &nbsp;|&nbsp; PAN: {{ $company->pan }}@endif<br>
            @if($company->mobile)Mobile: {{ $company->mobile }}@endif @if($company->email) &nbsp;|&nbsp; {{ $company->email }}@endif
        </td>
    </tr>
</table>
@include('pdf.invoices._parties')
@php($headerHtml = ob_get_clean())
@include('pdf.invoices._items', ['accent' => '#e9e9e9'])
@endif
</body></html>
