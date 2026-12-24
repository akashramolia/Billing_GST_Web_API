<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Lock bills month by month</x-slot>
        <x-slot name="description">
            Once a month is locked, no bill or voucher dated in it can be added, edited, cancelled or deleted.
            You can still open, print and share them. {{ $canUnlock ? '' : $hint }}
        </x-slot>
        <div style="overflow-x:auto">
            <table style="width:100%;font-size:14px;border-collapse:collapse">
                <thead>
                    <tr style="text-align:left;border-bottom:1px solid rgba(128,128,128,.35)">
                        <th style="padding:10px 8px">Month</th>
                        <th style="padding:10px 8px;text-align:right">Sales bills</th>
                        <th style="padding:10px 8px;text-align:right">All vouchers</th>
                        <th style="padding:10px 8px">Status</th>
                        <th style="padding:10px 8px">Locked by</th>
                        <th style="padding:10px 8px"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($months as $m)
                        <tr wire:key="month-{{ $m['month'] }}" style="border-bottom:1px solid rgba(128,128,128,.2)">
                            <td style="padding:10px 8px;font-weight:600">{{ $m['label'] }}</td>
                            <td style="padding:10px 8px;text-align:right">{{ $m['sales_count'] }}</td>
                            <td style="padding:10px 8px;text-align:right">{{ $m['vouchers_count'] }}</td>
                            <td style="padding:10px 8px">
                                <span style="display:inline-block"><x-filament::badge :color="$m['is_locked'] ? 'danger' : 'success'">{{ $m['is_locked'] ? 'Locked' : 'Open' }}</x-filament::badge></span>
                            </td>
                            <td style="padding:10px 8px">
                                @if ($m['is_locked'])
                                    {{ $m['locked_by'] ?? '—' }}, {{ \Carbon\CarbonImmutable::parse($m['locked_at'])->format('d-m-Y') }}
                                @endif
                            </td>
                            <td style="padding:10px 8px;text-align:right">
                                @if (! $m['is_locked'])
                                    {{ ($this->lockAction)(['month' => $m['month']]) }}
                                @elseif ($canUnlock)
                                    {{ ($this->unlockAction)(['month' => $m['month']]) }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr style="font-weight:700">
                        <td style="padding:10px 8px">Total</td>
                        <td style="padding:10px 8px;text-align:right">{{ array_sum(array_column($months, 'sales_count')) }}</td>
                        <td style="padding:10px 8px;text-align:right">{{ array_sum(array_column($months, 'vouchers_count')) }}</td>
                        <td style="padding:10px 8px" colspan="3">{{ count(array_filter($months, fn ($m) => $m['is_locked'])) }} locked</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
