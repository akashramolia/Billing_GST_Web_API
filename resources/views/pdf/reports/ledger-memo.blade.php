<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
{{-- Ledger statement, Memo style (T-281): credit side left, debit side right. Heights in pt match App\Pdf\LedgerPdf::M_*. --}}
@php($party = ($ledger?->name ?? 'Ledger').($ledger?->city ? ' ('.strtoupper((string) $ledger->city).')' : ''))
@php($period = 'From '.($from ? \Carbon\Carbon::parse($from)->format('d/m/Y') : '').' To '.($to ? \Carbon\Carbon::parse($to)->format('d/m/Y') : ''))
@php($cell = function (?array $c, string $side) {
    if ($c === null) return '<td class="am"></td><td class="tx"></td>';
    if (isset($c['bill'])) return '<td class="am"></td><td class="tx">Bill No<span class="bn">'.e($c['bill']).'</span></td>';
    $cls = 'am'.(! empty($c['bold']) ? ' b' : '').(! empty($c['subtotal']) ? ' st' : '').(! empty($c['total']) ? ' tot' : '');
    $text = trim(($c['date'] ?? '').' '.($c['text'] ?? ''));
    return '<td class="'.$cls.'">'.e($c['amount']).'</td><td class="tx'.(! empty($c['bold']) ? ' b' : '').'">'.e($text).'</td>';
})
<style>
    @page { margin: 28pt 30pt 24pt 30pt; }
    * { font-family: Helvetica, DejaVu Sans, sans-serif; }
    body { margin: 0; color: #000; font-size: 7.6pt; }
    .head { height: {{ \App\Pdf\LedgerPdf::M_HEAD }}pt; overflow: hidden; position: relative; }
    .head .co { text-align: center; font-size: 13pt; font-weight: bold; letter-spacing: 0.6pt; line-height: 17pt; margin-top: 2pt; }
    .head .ad { text-align: center; font-size: 7.2pt; line-height: 10pt; letter-spacing: 0.2pt; }
    .head .fr { position: absolute; left: 0; bottom: 18pt; font-size: 7.6pt; font-weight: bold; letter-spacing: 0.2pt; }
    .head .pe { position: absolute; left: 0; bottom: 4pt; font-size: 7.6pt; font-weight: bold; letter-spacing: 0.2pt; }
    .head .pg { position: absolute; right: 0; bottom: 4pt; font-size: 7.6pt; }
    table { width: 100%; border-collapse: collapse; }
    tr.cols td { height: {{ \App\Pdf\LedgerPdf::M_COLS - 2 }}pt; line-height: {{ \App\Pdf\LedgerPdf::M_COLS - 2 }}pt; border-top: 0.8pt solid #000; border-bottom: 0.8pt solid #000; font-size: 7.6pt; text-align: center; }
    td { padding: 0 2pt; height: {{ \App\Pdf\LedgerPdf::M_ROW }}pt; line-height: {{ \App\Pdf\LedgerPdf::M_ROW }}pt; white-space: nowrap; overflow: hidden; vertical-align: middle; }
    td.am { text-align: right; letter-spacing: 0.2pt; }
    td.tx { padding-left: 4pt; letter-spacing: 0.2pt; }
    .b { font-weight: bold; }
    .bn { padding-left: 24pt; }
    td.st { border-top: 0.8pt solid #000; }
    td.tot { font-weight: bold; border-top: 1.6pt solid #000; border-bottom: 2.4pt double #000; }
</style>
</head>
<body>
@foreach ($pages as $p => $pairs)
    <div @if (! $loop->last) style="page-break-after: always;" @endif>
        <div class="head">
            <div class="co">{{ $company->name }}</div>
            @foreach ($companyLines as $l)<div class="ad">{{ $l }}</div>@endforeach
            <div class="fr">Account Statement For {{ $party }}</div>
            <div class="pe">{{ $period }}</div>
            <div class="pg">Page : {{ $p + 1 }}</div>
        </div>
        <table>
            {{-- dompdf takes fixed column widths from the first row, so this empty row sets them. --}}
            <tr>@foreach ([76, 192, 76, 191] as $w)<td style="width: {{ $w }}pt; height: 0; line-height: 0; padding: 0"></td>@endforeach</tr>
            <tr class="cols"><td colspan="2" style="text-align:left; padding-left: 50pt">Credit Particulars</td><td colspan="2" style="text-align:left; padding-left: 52pt">Debit Particulars</td></tr>
            <tr><td colspan="4" style="height:2pt; line-height:2pt"></td></tr>
            @foreach ($pairs as [$l, $r])
                <tr>{!! $cell($l, 'l') !!}{!! $cell($r, 'r') !!}</tr>
            @endforeach
            @if ($loop->last)
                @foreach ($end as [$l, $r])
                    <tr>{!! $cell($l, 'l') !!}{!! $cell($r, 'r') !!}</tr>
                @endforeach
            @endif
        </table>
    </div>
@endforeach
</body>
</html>
