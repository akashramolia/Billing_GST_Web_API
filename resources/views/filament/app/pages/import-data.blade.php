<x-filament-panels::page>
    <form wire:submit="check">
        {{ $this->form }}
        <div style="margin-top:16px">
            <x-filament::button type="submit" icon="heroicon-o-magnifying-glass">Check file</x-filament::button>
        </div>
    </form>

    @if ($import = $this->getImport())
        @php($s = $import->summary)
        <x-filament::section>
            <x-slot name="heading">
                {{ ucfirst($import->type) }}: {{ $s['total'] ?? 0 }} rows · {{ $s['valid'] ?? 0 }} valid · {{ $s['invalid'] ?? 0 }} with errors · {{ $s['existing'] ?? 0 }} already exist
                <span style="font-size:13px;font-weight:400;color:#6b7280">({{ $import->status }})</span>
            </x-slot>

            @if (! empty($import->errors))
                <h3 style="font-weight:600;margin-bottom:8px">Errors</h3>
                <table style="width:100%;font-size:13px;margin-bottom:16px;border-collapse:collapse">
                    <thead><tr style="border-bottom:1px solid #d1d5db"><th style="text-align:left;padding:6px">Row</th><th style="text-align:left;padding:6px">Column</th><th style="text-align:left;padding:6px">Problem</th></tr></thead>
                    <tbody>
                        @foreach ($import->errors as $err)
                            <tr style="border-bottom:1px solid #f1f5f9"><td style="padding:4px 6px">{{ $err['row'] }}</td><td style="padding:4px 6px">{{ $err['column'] }}</td><td style="padding:4px 6px;color:#dc2626">{{ $err['message'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if (! empty($s['preview']))
                <h3 style="font-weight:600;margin-bottom:8px">Preview (first 50 rows)</h3>
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:13px;border-collapse:collapse">
                        <thead><tr style="border-bottom:1px solid #d1d5db">
                            @foreach (array_keys($s['preview'][0]) as $col)<th style="text-align:left;padding:6px">{{ \Illuminate\Support\Str::headline($col) }}</th>@endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($s['preview'] as $row)
                                <tr style="border-bottom:1px solid #f1f5f9;{{ $row['ok'] ? '' : 'background:#fef2f2' }}">
                                    @foreach ($row as $v)<td style="padding:4px 6px">{{ is_bool($v) ? ($v ? 'yes' : 'no') : $v }}</td>@endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($import->status === 'validated')
                <div style="margin-top:16px">
                    <x-filament::button wire:click="commit" icon="heroicon-o-check" color="success">Import now</x-filament::button>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
