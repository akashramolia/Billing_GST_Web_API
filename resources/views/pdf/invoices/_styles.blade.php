<style>
    @page { margin: 13.5pt 15pt {{ 13.5 + $f['footer'] }}pt 15pt; }
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: 8.5px; color: #111; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    .b td, .b th { border: 0.6px solid #444; padding: 3px 4px; vertical-align: top; }
    .num { text-align: right; }
    .c { text-align: center; }
    .muted { color: #555; }
    .h { font-size: 15px; font-weight: bold; }
    .title { font-size: 12px; font-weight: bold; letter-spacing: 1px; }
    .wm { position: fixed; top: 35%; left: 15%; font-size: 70px; color: rgba(200,0,0,0.18); transform: rotate(-30deg); }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    tr.pdf-filler td { padding: 0; }
    th.pdf-head, td.pdf-end { padding: 0 !important; border: none !important; font-weight: normal; text-align: left; }
    @unless($f['footer_only']) #pdf-footer { position: fixed; left: 0; right: 0; bottom: -{{ $f['footer'] }}pt; height: {{ $f['footer'] }}pt; } @endunless
</style>
