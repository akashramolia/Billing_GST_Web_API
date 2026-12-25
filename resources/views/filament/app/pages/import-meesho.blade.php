<x-filament-panels::page>
    <form wire:submit="check">
        {{ $this->form }}
        <div style="margin-top:16px">
            <x-filament::button type="submit" icon="heroicon-o-magnifying-glass">Check files</x-filament::button>
        </div>
    </form>

    @if ($import = $this->getImport())
        @php($s = $import->summary)
        @php($t = $s['totals'])
        @php($money = fn ($v) => \App\Support\Money::format($v))
        @php($month = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $s['month'])->format('F Y'))
        <x-filament::section>
            <x-slot name="heading">{{ $month }}: {{ $s['valid'] }} {{ $s['valid'] === 1 ? 'bill' : 'bills' }} ready{{ $s['existing'] ? ' · '.$s['existing'].' already in your books' : '' }}</x-slot>

            @foreach ($import->errors ?? [] as $err)
                <p style="font-size:14px;color:#dc2626">{{ $err['message'] }}</p>
            @endforeach
            @if ($import->errors)
                <p style="font-size:14px;font-weight:600;margin:8px 0 12px">Nothing can be imported until this is corrected.</p>
            @endif

            <div style="overflow-x:auto;margin-bottom:16px">
                <table style="font-size:14px;border-collapse:collapse;min-width:420px">
                    <thead><tr style="border-bottom:1px solid #d1d5db">
                        <th style="text-align:left;padding:6px 16px 6px 6px"></th><th style="text-align:right;padding:6px 16px">Quantity</th>
                        <th style="text-align:right;padding:6px 16px">Taxable value</th><th style="text-align:right;padding:6px">Total with GST</th>
                    </tr></thead>
                    <tbody>
                        <tr><td style="padding:4px 16px 4px 6px">Sales in the file</td><td style="text-align:right;padding:4px 16px">{{ $t['sales_qty'] }}</td><td style="text-align:right;padding:4px 16px">{{ $money($t['sales_taxable']) }}</td><td style="text-align:right;padding:4px 6px">{{ $money($t['sales_total']) }}</td></tr>
                        <tr><td style="padding:4px 16px 4px 6px">Less returns</td><td style="text-align:right;padding:4px 16px">{{ $t['returns_qty'] }}</td><td style="text-align:right;padding:4px 16px">{{ $money($t['returns_taxable']) }}</td><td style="text-align:right;padding:4px 6px">{{ $money($t['returns_total']) }}</td></tr>
                        <tr style="border-top:1px solid #d1d5db;font-weight:600"><td style="padding:4px 16px 4px 6px">Goes in your books</td><td></td><td style="text-align:right;padding:4px 16px">{{ $money($t['net_taxable']) }}</td><td style="text-align:right;padding:4px 6px">{{ $money($t['net_total']) }}</td></tr>
                    </tbody>
                </table>
            </div>

            <p style="font-size:14px;margin-bottom:12px">
                Party: <strong>{{ $s['party'] }}</strong>{{ $s['new_party'] ? ' (new ledger)' : '' }} · GSTR-1: B2C small
                @if ($s['new_products'])<br>New products: {{ implode(', ', $s['new_products']) }}@endif
            </p>
            @foreach ($s['notes'] as $note)
                <p style="font-size:13px;color:#b45309">{{ $note }}</p>
            @endforeach

            <div style="overflow-x:auto;margin-top:8px">
                <table style="width:100%;font-size:13px;border-collapse:collapse">
                    <thead><tr style="border-bottom:1px solid #d1d5db">
                        <th style="text-align:left;padding:6px">State</th><th style="text-align:left;padding:6px">Product</th>
                        <th style="text-align:right;padding:6px">Sold</th><th style="text-align:right;padding:6px">Returned</th><th style="text-align:right;padding:6px">Net qty</th>
                        <th style="text-align:right;padding:6px">Net taxable</th><th style="text-align:right;padding:6px">CGST</th><th style="text-align:right;padding:6px">SGST</th>
                        <th style="text-align:right;padding:6px">IGST</th><th style="text-align:right;padding:6px">Bill total</th><th style="text-align:left;padding:6px">Status</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($s['preview'] as $d)
                            @php($sign = $d['type'] === 'credit_note' ? '-' : '')
                            @foreach ($d['lines'] as $n => $l)
                                <tr style="{{ $loop->last ? 'border-bottom:1px solid #e2e8f0;' : '' }}{{ $d['existing'] ? 'color:#6b7280' : '' }}">
                                    <td style="padding:4px 6px;white-space:nowrap">{{ $n === 0 ? $d['state'] : '' }}</td>
                                    <td style="padding:4px 6px;white-space:nowrap">{{ $l['product'] }}</td>
                                    <td style="padding:4px 6px;text-align:right">{{ $l['sales_qty'] }}</td>
                                    <td style="padding:4px 6px;text-align:right">{{ $l['returns_qty'] }}</td>
                                    <td style="padding:4px 6px;text-align:right">{{ $sign.$l['qty'] }}</td>
                                    <td style="padding:4px 6px;text-align:right">{{ $sign.$money($l['taxable']) }}</td>
                                    @foreach (['cgst', 'sgst', 'igst', 'total'] as $k)
                                        <td style="padding:4px 6px;text-align:right">{{ $n === 0 ? ($money($d[$k]) === '0.00' ? '' : $sign).$money($d[$k]) : '' }}</td>
                                    @endforeach
                                    <td style="padding:4px 6px;white-space:nowrap">@if ($n === 0){{ $d['type_label'] }} · {{ $d['status'] }}@endif</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                    <tfoot><tr style="font-weight:600;border-top:1px solid #d1d5db">
                        <td style="padding:6px" colspan="5">Total</td>
                        @foreach (['net_taxable', 'net_cgst', 'net_sgst', 'net_igst', 'net_total'] as $k)
                            <td style="padding:6px;text-align:right">{{ $money($t[$k]) }}</td>
                        @endforeach
                        <td></td>
                    </tr></tfoot>
                </table>
            </div>

            @if ($import->status === 'validated' && $s['valid'] > 0)
                <div style="margin-top:16px">
                    <x-filament::button wire:click="importNow" wire:loading.attr="disabled" icon="heroicon-o-check" color="success">
                        Save {{ $s['valid'] }} {{ $s['valid'] === 1 ? 'bill' : 'bills' }}
                    </x-filament::button>
                </div>
            @elseif ($import->status === 'committed')
                <p style="margin-top:12px;font-size:14px;font-weight:600">{{ \App\Filament\App\Pages\ImportMeesho::resultLine($s) }}</p>
            @elseif (! $import->errors)
                <p style="margin-top:12px;font-size:14px;color:#b45309">This month is already in your books. To import it again, delete its Meesho bills first.</p>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
