{{-- History of a voucher or master (T-140): who did what, when, and for edits each field's old → new value. Same data as the app's History screen. --}}
@php
    /** @var list<array<string, mixed>> $entries */
    $colors = ['created' => '#0E9F6E', 'updated' => '#1B27C1', 'cancelled' => '#EA8B0F', 'deleted' => '#DC2626'];
@endphp
<style>
    .ah { display: flex; flex-direction: column; gap: 12px; font-size: 13px; }
    .ah-item { border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 14px; background: #fff; }
    html.dark .ah-item { border-color: rgba(255,255,255,.1); background: transparent; }
    .ah-head { display: flex; align-items: center; gap: 10px; }
    .ah-dot { width: 9px; height: 9px; border-radius: 999px; flex: none; }
    .ah-ev { font-weight: 700; }
    .ah-who { color: #64748b; margin-left: auto; text-align: right; }
    .ah-sum { color: #64748b; margin-top: 2px; padding-left: 19px; }
    .ah-tbl { width: 100%; margin-top: 8px; border-collapse: collapse; }
    .ah-tbl th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #64748b; font-weight: 600; padding: 4px 6px; border-bottom: 1px solid #e5e7eb; }
    .ah-tbl td { padding: 6px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
    html.dark .ah-tbl th, html.dark .ah-tbl td { border-color: rgba(255,255,255,.08); }
    .ah-from { color: #b91c1c; text-decoration: line-through; text-decoration-color: rgba(185,28,28,.35); }
    .ah-to { color: #047857; font-weight: 600; }
    .ah-none { color: #94a3b8; }
</style>
@if ($entries === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">No history yet. Changes made from now on are listed here.</p>
@else
    <div class="ah">
        @foreach ($entries as $e)
            <div class="ah-item">
                <div class="ah-head">
                    <span class="ah-dot" style="background: {{ $colors[$e['event']] ?? '#64748b' }}"></span>
                    <span class="ah-ev" style="color: {{ $colors[$e['event']] ?? 'inherit' }}">{{ $e['event_label'] }}</span>
                    <span class="ah-who">
                        <b style="color: inherit">{{ $e['user'] ?? 'System' }}</b><br>
                        {{ $e['at'] ? \Illuminate\Support\Carbon::parse($e['at'])->format('d-m-Y h:i A') : '' }}
                    </span>
                </div>
                @if ($e['summary'] !== $e['event_label'])
                    <div class="ah-sum">{{ $e['summary'] }}</div>
                @endif
                @if ($e['changes'] !== [])
                    <table class="ah-tbl">
                        <thead><tr><th style="width: 28%">Field</th><th>Before</th><th>After</th></tr></thead>
                        <tbody>
                            @foreach ($e['changes'] as $c)
                                <tr>
                                    <td>{{ $c['label'] }}</td>
                                    <td>@if ($c['from'] === null)<span class="ah-none">—</span>@else<span class="ah-from">{{ $c['from'] }}</span>@endif</td>
                                    <td>@if ($c['to'] === null)<span class="ah-none">—</span>@else<span class="ah-to">{{ $c['to'] }}</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endforeach
    </div>
@endif
