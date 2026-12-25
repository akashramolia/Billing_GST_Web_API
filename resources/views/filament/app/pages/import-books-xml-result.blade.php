{{-- What an XML file brings, per kind and line by line (module 21, T-272). --}}
@php($kinds = $s['kinds'] ?? [])
<x-filament::section>
    <x-slot name="heading">
        {{ $s['valid'] ?? 0 }} ready · {{ $s['invalid'] ?? 0 }} with problems · {{ $s['existing'] ?? 0 }} already in your books · {{ $s['left_out'] ?? 0 }} left out
    </x-slot>

    <div style="overflow-x:auto;margin-bottom:16px">
        <table style="width:100%;font-size:13px;border-collapse:collapse">
            <thead><tr style="border-bottom:1px solid #d1d5db">
                <th style="text-align:left;padding:6px">Kind</th><th style="text-align:right;padding:6px">In the file</th>
                <th style="text-align:right;padding:6px">Ready</th><th style="text-align:right;padding:6px">Already here</th>
                <th style="text-align:right;padding:6px">With problems</th><th style="text-align:right;padding:6px">Left out</th>
                <th style="text-align:right;padding:6px">Amount ready</th>
            </tr></thead>
            <tbody>
                @foreach ($kinds as $k)
                    <tr style="border-bottom:1px solid #f1f5f9">
                        <td style="padding:4px 6px">{{ $k['kind'] }}</td>
                        @foreach (['total', 'ready', 'existing', 'problems', 'left_out'] as $c)
                            <td style="padding:4px 6px;text-align:right{{ $c === 'problems' && $k[$c] > 0 ? ';color:#dc2626' : '' }}">{{ $k[$c] }}</td>
                        @endforeach
                        <td style="padding:4px 6px;text-align:right">{{ in_array($k['kind'], ['Ledger', 'Item'], true) ? '' : \App\Support\Money::format($k['amount']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr style="border-top:1px solid #d1d5db;font-weight:600">
                <td style="padding:6px">Total</td>
                @foreach (['total', 'ready', 'existing', 'problems', 'left_out'] as $c)
                    <td style="padding:6px;text-align:right">{{ array_sum(array_column($kinds, $c)) }}</td>
                @endforeach
                <td style="padding:6px;text-align:right">{{ \App\Support\Money::format($s['amount'] ?? '0') }}</td>
            </tr></tfoot>
        </table>
    </div>

    <p style="font-size:14px;margin-bottom:12px">
        @if (($s['new_ledgers'] ?? []) !== [])
            <strong>{{ count($s['new_ledgers']) }} new {{ count($s['new_ledgers']) === 1 ? 'ledger' : 'ledgers' }}</strong>: {{ implode(', ', array_slice($s['new_ledgers'], 0, 30)) }}{{ count($s['new_ledgers']) > 30 ? ' and more' : '' }}.<br>
        @endif
        @if (($s['new_products'] ?? []) !== [])
            <strong>{{ count($s['new_products']) }} new {{ count($s['new_products']) === 1 ? 'item' : 'items' }}</strong>: {{ implode(', ', array_slice($s['new_products'], 0, 30)) }}{{ count($s['new_products']) > 30 ? ' and more' : '' }}.<br>
        @endif
        @if (($s['openings_in_file'] ?? 0) > 0)
            <strong>{{ $s['openings_in_file'] }}</strong> {{ $s['openings_in_file'] === 1 ? 'opening balance is' : 'opening balances are' }} in the file. An opening balance you already have here is kept.
        @endif
    </p>

    <div style="overflow-x:auto;max-height:520px;overflow-y:auto">
        <table style="width:100%;font-size:13px;border-collapse:collapse">
            <thead><tr style="border-bottom:1px solid #d1d5db">
                <th style="text-align:left;padding:6px">Kind</th><th style="text-align:left;padding:6px">No. / name</th>
                <th style="text-align:left;padding:6px">Date</th><th style="text-align:left;padding:6px">Party / group</th>
                <th style="text-align:right;padding:6px">Amount</th><th style="text-align:left;padding:6px">Status</th><th style="text-align:left;padding:6px">Notes</th>
            </tr></thead>
            <tbody>
                @foreach ($s['preview'] ?? [] as $row)
                    <tr style="border-bottom:1px solid #f1f5f9;{{ in_array($row['status'], ['Already in your books', 'Left out'], true) ? 'color:#6b7280' : '' }}">
                        <td style="padding:4px 6px;white-space:nowrap">{{ $row['kind'] }}</td>
                        <td style="padding:4px 6px">{{ $row['number'] }}</td>
                        <td style="padding:4px 6px;white-space:nowrap">{{ $row['date'] }}</td>
                        <td style="padding:4px 6px">{{ $row['party'] }}</td>
                        <td style="padding:4px 6px;text-align:right">{{ $row['total'] === null ? '' : \App\Support\Money::format($row['total']) }}</td>
                        <td style="padding:4px 6px;white-space:nowrap;{{ $row['status'] === 'Has problems' ? 'color:#dc2626' : '' }}">{{ $row['status'] }}</td>
                        <td style="padding:4px 6px;{{ $row['status'] === 'Has problems' ? 'color:#dc2626' : 'color:#b45309' }}">{{ $row['notes'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if (($s['total'] ?? 0) > count($s['preview'] ?? []))
        <p style="font-size:13px;color:#6b7280;margin-top:8px">Showing {{ count($s['preview'] ?? []) }} of {{ $s['total'] }} lines, those with problems first.</p>
    @endif

    @if ($import->status === 'validated')
        <div style="margin-top:16px">
            @if ((int) ($s['valid'] ?? 0) > 0)
                <x-filament::button wire:click="importNow" icon="heroicon-o-check" color="success">Import what is ready</x-filament::button>
            @else
                <p style="font-size:14px;color:#b45309">Nothing new in this file can be imported. See the notes above.</p>
            @endif
        </div>
    @elseif ($import->status === 'committed')
        <p style="margin-top:12px;font-size:14px;font-weight:600">{{ \App\Filament\App\Pages\ImportSalesXml::booksLine($s) }}</p>
    @endif
</x-filament::section>
