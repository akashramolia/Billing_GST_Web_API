<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
{{-- Ledger statement, Traditional layout (T-281). Heights in pt match App\Pdf\LedgerPdf::T_* so each planned page is one printed page. --}}
@php($period = ($from ? \Carbon\Carbon::parse($from)->format('j-M-y') : '').' to '.($to ? \Carbon\Carbon::parse($to)->format('j-M-y') : ''))
@php($party = $ledger?->name ?? 'Ledger')
<style>
    @page { margin: 28pt 30pt 24pt 30pt; }
    * { font-family: Helvetica, DejaVu Sans, sans-serif; }
    body { margin: 0; color: #000; font-size: 8.6pt; }
    .head1 { height: {{ \App\Pdf\LedgerPdf::T_HEAD_FIRST }}pt; overflow: hidden; text-align: center; position: relative; }
    .head1 .co { font-size: 10.5pt; font-weight: bold; margin-top: 4pt; line-height: 13pt; }
    .head1 .ad { font-size: 8pt; line-height: 10.5pt; }
    .head1 .pa { font-size: 10pt; font-weight: bold; margin-top: 9pt; line-height: 13pt; }
    .head1 .la { font-size: 8pt; line-height: 11pt; }
    .head1 .pe { font-size: 7.5pt; margin-top: 10pt; line-height: 10pt; }
    .head1 .pg { position: absolute; right: 2pt; bottom: 2pt; font-size: 7.5pt; }
    .head2 { height: {{ \App\Pdf\LedgerPdf::T_HEAD_NEXT }}pt; overflow: hidden; position: relative; }
    .head2 .co { font-size: 7pt; font-weight: bold; margin-top: 12pt; line-height: 9pt; }
    .head2 .ln { font-size: 6.5pt; line-height: 9pt; }
    .head2 .pg { position: absolute; right: 2pt; bottom: 6pt; font-size: 6.5pt; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 0 2pt; height: {{ \App\Pdf\LedgerPdf::T_ROW }}pt; line-height: {{ \App\Pdf\LedgerPdf::T_ROW }}pt; white-space: nowrap; overflow: hidden; vertical-align: middle; }
    tr.cols td { height: 16pt; line-height: 16pt; font-weight: bold; font-size: 8pt; border-top: 0.8pt solid #000; border-bottom: 0.8pt solid #000; }
    tr.cols td.nr { font-weight: normal; font-size: 6.5pt; }
    tr.size td { height: 0; line-height: 0; padding: 0; }
    tr.gap td { height: 6pt; line-height: 6pt; }
    tr.big td { height: 16pt; line-height: 16pt; }
    .dt { text-align: right; font-size: 8pt; }
    .side { font-size: 7pt; }
    .ac { font-weight: bold; }
    .na { font-size: 5.6pt; }
    .ty { font-weight: bold; font-size: 6.6pt; }
    .no { text-align: right; font-size: 8pt; }
    .n { text-align: right; }
    .sm { font-size: 7pt; }
    .tl { border-top: 0.8pt solid #000; }
    .bl { border-bottom: 0.8pt solid #000; }
    .bb { font-weight: bold; }
    .cont { text-align: right; font-size: 7pt; padding-top: 3pt; border-top: 0.8pt solid #000; margin-top: 8pt; }
</style>
</head>
<body>
@foreach ($pages as $p => $page)
    @php($lastPage = $loop->last)
    <div @if (! $lastPage) style="page-break-after: always;" @endif>
        @if ($p === 0)
            <div class="head1">
                <div class="co">{{ $company->name }}</div>
                @foreach ($companyLines as $l)<div class="ad">{{ $l }}</div>@endforeach
                <div class="pa">{{ $party }}</div>
                <div class="la">Ledger Account</div>
                @foreach ($ledgerLines as $l)<div class="la">{{ $l }}</div>@endforeach
                <div class="pe">{{ $period }}</div>
                <div class="pg">Page {{ $p + 1 }}</div>
            </div>
        @else
            <div class="head2">
                <div class="co">{{ $company->name }}</div>
                <div class="ln">{{ $party }} &nbsp;&nbsp; Ledger Account &nbsp;&nbsp; : {{ $period }}</div>
                <div class="pg">Page {{ $p + 1 }}</div>
            </div>
        @endif
        <table>
            {{-- dompdf takes fixed column widths from the first row, so this empty row sets them. --}}
            <tr class="size">@foreach ([42, 12, 104, 128, 50, 74, 62, 63] as $w)<td style="width: {{ $w }}pt"></td>@endforeach</tr>
            <tr class="cols">
                <td style="text-align:center">Date</td><td colspan="2">Particulars</td><td class="nr">Narration</td>
                <td class="nr" style="font-size:7.5pt">Vch Type</td><td class="nr n" style="font-size:7.5pt">Vch No.</td><td class="n">Debit</td><td class="n">Credit</td>
            </tr>
            <tr class="gap"><td colspan="8"></td></tr>
            @if ($page['forward'])
                <tr class="big"><td></td><td colspan="3">&nbsp;&nbsp;Brought Forward</td><td></td><td></td><td class="n sm">{{ $page['forward'][0] }}</td><td class="n sm">{{ $page['forward'][1] }}</td></tr>
                <tr class="gap"><td colspan="8"></td></tr>
            @endif
            @foreach ($page['rows'] as $r)
                <tr>
                    <td class="dt">{{ $r['date'] }}</td>
                    <td class="side">{{ $r['side'] }}</td>
                    <td class="ac">{{ $r['account'] }}</td>
                    <td class="na">{{ $r['narration'] }}</td>
                    <td class="ty">{{ $r['type'] }}</td>
                    <td class="no">{{ $r['number'] }}</td>
                    <td class="n">{{ $r['debit'] }}</td>
                    <td class="n">{{ $r['credit'] }}</td>
                </tr>
            @endforeach
            @if ($page['carry'])
                <tr class="big"><td></td><td colspan="3">&nbsp;&nbsp;Carried Over</td><td></td><td></td><td class="n sm tl">{{ $page['carry'][0] }}</td><td class="n sm tl">{{ $page['carry'][1] }}</td></tr>
            @else
                <tr class="gap"><td colspan="8"></td></tr>
                <tr class="big"><td colspan="6"></td><td class="n sm tl">{{ $end['debit'] }}</td><td class="n sm tl">{{ $end['credit'] }}</td></tr>
                @if ($end['closing'])
                    <tr class="big">
                        <td></td><td class="side">{{ $end['closing_side'] }}</td><td class="ac" colspan="2">&nbsp;&nbsp;&nbsp;Closing Balance</td><td></td><td></td>
                        <td class="n bl">{{ $end['closing_side'] === 'To' ? $end['closing'] : '' }}</td><td class="n bl">{{ $end['closing_side'] === 'By' ? $end['closing'] : '' }}</td>
                    </tr>
                @endif
                <tr class="big"><td colspan="6"></td><td class="n sm bb bl {{ $end['closing'] ? '' : 'tl' }}">{{ $end['total'] }}</td><td class="n sm bb bl {{ $end['closing'] ? '' : 'tl' }}">{{ $end['total'] }}</td></tr>
            @endif
        </table>
        @if ($page['carry'])
            <div class="cont">continued ...</div>
        @endif
    </div>
@endforeach
</body>
</html>
