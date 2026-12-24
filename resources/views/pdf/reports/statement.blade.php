<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
{{-- Tally / Miracle P&L and Balance Sheet PDF (T-142): centred header like both packages print. --}}
@php($st = $meta['statement'])
@php($miracle = $st['format'] === 'miracle')
<style>
    @page { margin: 28px 30px 44px; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 8.3px; color: #111827; margin: 0; }
    .hd { text-align: center; }
    .co { font-size: 14px; font-weight: bold; color: #0B1460; }
    .ad { font-size: 8px; color: #374151; margin-top: 2px; line-height: 1.35; }
    .ti { font-size: 11px; font-weight: bold; margin-top: 8px; }
    .pd { font-size: 8.5px; margin-top: 1px; }
    .mh { width: 100%; border-collapse: collapse; margin-top: 8px; }
    .mh td { font-size: 9px; }
    .st { width: 100%; border-collapse: collapse; margin-top: 8px; }
    .st thead { display: table-header-group; }
    .st th.st-ph { border: none; padding: 0 0 2px; font-weight: normal; text-align: left; }
    .st th { font-size: 8px; font-weight: bold; padding: 5px 4px; border-top: 0.8px solid #111827; border-bottom: 0.8px solid #111827; }
    .st td { padding: 1.6px 4px; vertical-align: top; }
    .st .st-t { text-align: left; }
    .st .st-n { text-align: right; white-space: nowrap; }
    .st .st-t { word-wrap: break-word; }
    .st .st-mid { border-left: 0.8px solid #111827; }
    .st .st-head, .st .st-head-a, .st .st-result, .st .st-result-a, .st .st-side, .st .st-subtotal, .st .st-subtotal-a { font-weight: bold; }
    .st .st-side { padding-top: 8px; text-transform: uppercase; }
    .st .st-sub, .st .st-sub-a { font-style: italic; }
    .st-miracle .st-total-a { font-weight: bold; border-top: 0.6px solid #111827; }
    .st .st-total { font-style: italic; }
    .st .st-p { color: #4b5563; }
    .st .st-sec td { font-weight: bold; padding: 6px 4px 3px; text-decoration: underline; }
    .st .st-tot td { font-weight: bold; border-top: 0.8px solid #111827; border-bottom: 0.8px solid #111827; padding: 4px; }
    .st a { color: #111827; text-decoration: none; }
    tr { page-break-inside: avoid; }
    .st-note { margin-top: 6px; font-size: 7.5px; color: #4b5563; }
    .sig { margin-top: 26px; text-align: right; font-size: 8px; }
</style>
</head>
<body>
    {{-- Company and title block: repeated at the top of every page (T-214). --}}
    @php(ob_start())
    <div class="hd">
        @if ($logo)<img src="{{ $logo }}" style="max-height:60px;max-width:240px;margin-bottom:4px"><br>@endif
        <div class="co">{{ $company->name }}</div>
        <div class="ad">
            @if ($address !== ''){{ $address }}<br>@endif
            @if ($company->gstin)GSTIN {{ $company->gstin }}@endif
            @if ($company->email)@if ($company->gstin) · @endif E-Mail : {{ $company->email }}@endif
        </div>
        @unless ($miracle)
            <div class="ti">{{ $st['kind'] === 'pl' ? 'Profit & Loss A/c' : 'Balance Sheet' }}</div>
            <div class="pd">{{ \App\Domain\Reports\FinalStatement::periodLabel($meta['filters']['from'], $meta['filters']['to'], 'tally') }}</div>
        @endunless
    </div>
    @if ($miracle)
        <table class="mh"><tr>
            <td><b style="font-size:11px">{{ $st['kind'] === 'pl' ? 'Profit & Loss Account' : 'Balance Sheet' }}</b><br>{{ $st['kind'] === 'pl' ? $st['amount_label'] : \App\Domain\Reports\FinalStatement::periodLabel($meta['filters']['from'], $meta['filters']['to'], 'miracle') }}</td>
        </tr></table>
    @endif
    @php($pageHeader = ob_get_clean())

    @include('reports.statement', ['st' => $st, 'links' => [], 'pageHeader' => $pageHeader])

    <div class="sig">For {{ $company->name }}<br><br><br>Authorised signatory</div>
</body>
</html>
