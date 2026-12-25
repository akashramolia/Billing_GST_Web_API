<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Your plan: {{ $current?->name ?? 'Free' }}</x-slot>
        <x-slot name="description">
            You use {{ $used['companies'] }} {{ \Illuminate\Support\Str::plural('company', $used['companies']) }}
            and {{ $used['users'] }} {{ \Illuminate\Support\Str::plural('user', $used['users']) }}.
            To change your plan, write to {{ $support }}.
        </x-slot>
        <div style="overflow-x:auto">
            <table style="width:100%; border-collapse:collapse; font-size:14px">
                <thead>
                    <tr>
                        <th style="text-align:left; padding:10px 12px"></th>
                        @foreach ($plans as $plan)
                            <th scope="col" style="padding:10px 12px; text-align:center; white-space:nowrap">
                                {{ $plan->name }}
                                @if ($plan->is($current))
                                    <div style="display:flex; justify-content:center; margin-top:4px"><x-filament::badge color="success">Your plan</x-filament::badge></div>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $label => $cells)
                        <tr style="border-top:1px solid rgba(128,128,128,.25)">
                            <th scope="row" style="text-align:left; font-weight:500; padding:10px 12px">{{ $label }}</th>
                            @foreach ($cells as $cell)
                                <td style="padding:10px 12px; text-align:center; white-space:nowrap">
                                    @if ($cell === true)
                                        <span role="img" aria-label="Included" style="color:#15803d; font-weight:700">✓</span>
                                    @elseif ($cell === false)
                                        <span role="img" aria-label="Not included" style="opacity:.4">–</span>
                                    @else
                                        {{ $cell }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
