<x-filament-panels::page>
    {{ $this->form }}

    @php($r = $this->result())
    @php($meta = $r['meta'])
    @php($fmt = function ($v, $type) {
        if ($v === null || $v === '') return '';
        return match ($type) {
            'money' => \App\Support\Money::format($v),
            'qty' => rtrim(rtrim((string) $v, '0'), '.') === '' ? '0' : rtrim(rtrim((string) $v, '0'), '.'),
            'date' => \Illuminate\Support\Carbon::parse($v)->format('d-m-Y'),
            default => is_array($v) ? json_encode($v) : (string) $v,
        };
    })

    <x-filament::section>
        <x-slot name="heading">{{ $meta['title'] ?? '' }}
            @if (! empty($meta['filters']['from']))
                <span style="font-size:13px;font-weight:400;color:#6b7280">· {{ \Illuminate\Support\Carbon::parse($meta['filters']['from'])->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($meta['filters']['to'])->format('d-m-Y') }}</span>
            @endif
        </x-slot>
        <x-slot name="afterHeader">
            <div style="display:flex;gap:8px">
                <x-filament::button tag="a" :href="$this->exportUrl('pdf')" target="_blank" icon="heroicon-o-printer" size="sm" color="gray">PDF / print</x-filament::button>
                <x-filament::button tag="a" :href="$this->exportUrl('xlsx')" icon="heroicon-o-table-cells" size="sm" color="gray">Excel</x-filament::button>
            </div>
        </x-slot>

        @if ($r['error'])
            <p style="color:#dc2626">{{ $r['error'] }}</p>
        @elseif (count($r['rows']) === 0)
            <p style="color:#6b7280">No entries for this period.</p>
        @else
            <div style="overflow-x:auto">
                <table style="width:100%;font-size:13px;border-collapse:collapse">
                    <thead>
                        <tr style="border-bottom:1px solid #d1d5db">
                            @foreach ($meta['columns'] as $c)
                                <th style="padding:8px;font-weight:600;{{ in_array($c['type'], ['money', 'qty', 'int']) ? 'text-align:right' : 'text-align:left' }}">{{ $c['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($r['rows'] as $row)
                            <tr style="border-bottom:1px solid #f1f5f9;{{ (isset($row['level']) && $row['level'] === 0) || ! empty($row['_bold']) ? 'font-weight:600' : '' }}">
                                @foreach ($meta['columns'] as $c)
                                    <td style="padding:5px 8px;{{ in_array($c['type'], ['money', 'qty', 'int']) ? 'text-align:right;font-variant-numeric:tabular-nums;' : '' }}{{ $loop->first && isset($row['level']) ? 'padding-left:'.(8 + 16 * (int) $row['level']).'px' : '' }}">{{ $fmt($row[$c['key']] ?? null, $c['type']) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    @if (! empty($meta['totals']))
                        <tfoot>
                            <tr style="font-weight:700;border-top:2px solid #9ca3af">
                                @foreach ($meta['columns'] as $i => $c)
                                    <td style="padding:8px;{{ in_array($c['type'], ['money', 'qty', 'int']) ? 'text-align:right;font-variant-numeric:tabular-nums;' : '' }}">
                                        @if ($i === 0) Total @endif
                                        @if (isset($meta['totals'][$c['key']]) && ! is_array($meta['totals'][$c['key']])) {{ $fmt($meta['totals'][$c['key']], $c['type']) }} @endif
                                    </td>
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            @php($extra = collect($meta['totals'] ?? [])->reject(fn ($v, $k) => collect($meta['columns'])->pluck('key')->contains($k) || is_array($v)))
            @if ($extra->isNotEmpty())
                <div style="margin-top:16px;display:flex;flex-wrap:wrap;gap:24px;font-size:13px">
                    @foreach ($extra as $k => $v)
                        <div><span style="color:#6b7280">{{ \Illuminate\Support\Str::headline($k) }}:</span> <span style="font-weight:600">{{ is_numeric($v) ? \App\Support\Money::format($v) : $v }}</span></div>
                    @endforeach
                </div>
            @endif
        @endif
    </x-filament::section>
</x-filament-panels::page>
