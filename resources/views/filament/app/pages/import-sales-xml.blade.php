<x-filament-panels::page>
    <form wire:submit="check">
        {{ $this->form }}
        <div style="margin-top:16px">
            <x-filament::button type="submit" icon="heroicon-o-magnifying-glass">Check file</x-filament::button>
        </div>
    </form>

    @php($import = $this->getImport())
    @if ($import?->type === \App\Domain\Import\BooksXmlImporter::TYPE)
        @include('filament.app.pages.import-books-xml-result', ['import' => $import, 's' => $import->summary])
    @elseif ($import)
        @php($s = $import->summary)
        @php($newClients = $s['new_clients'] ?? [])
        @php($newProducts = $s['new_products'] ?? [])
        <x-filament::section>
            <x-slot name="heading">
                {{ $s['total'] ?? 0 }} bills · {{ $s['valid'] ?? 0 }} ready · {{ $s['invalid'] ?? 0 }} with problems · {{ $s['existing'] ?? 0 }} already in your books
            </x-slot>

            @if ($newClients !== [] || $newProducts !== [])
                <p style="font-size:14px;margin-bottom:12px">
                    @if ($newClients !== [])
                        <strong>{{ count($newClients) }} new {{ count($newClients) === 1 ? 'client' : 'clients' }}</strong> will be added: {{ implode(', ', $newClients) }}.<br>
                    @endif
                    @if ($newProducts !== [])
                        <strong>{{ count($newProducts) }} new {{ count($newProducts) === 1 ? 'product' : 'products' }}</strong> will be added: {{ implode(', ', $newProducts) }}.
                    @endif
                </p>
            @endif

            <div style="overflow-x:auto">
                <table style="width:100%;font-size:13px;border-collapse:collapse">
                    <thead><tr style="border-bottom:1px solid #d1d5db">
                        <th style="text-align:left;padding:6px">Bill no.</th><th style="text-align:left;padding:6px">Date</th>
                        <th style="text-align:left;padding:6px">Client</th><th style="text-align:right;padding:6px">Items</th>
                        <th style="text-align:right;padding:6px">Total in file</th><th style="text-align:right;padding:6px">Total here</th>
                        <th style="text-align:left;padding:6px">Status</th><th style="text-align:left;padding:6px">Notes</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($s['preview'] ?? [] as $row)
                            <tr style="border-bottom:1px solid #f1f5f9;{{ $row['existing'] ? 'color:#6b7280' : ($row['ok'] ? '' : 'background:#fef2f2') }}">
                                <td style="padding:4px 6px;white-space:nowrap">{{ $row['number'] }}</td>
                                <td style="padding:4px 6px;white-space:nowrap">{{ $row['date'] }}</td>
                                <td style="padding:4px 6px">{{ $row['party'] }}@if ($row['party_status'] === 'new') <span style="color:#2563eb">(new)</span>@elseif ($row['party_status'] === 'cash') <span style="color:#6b7280">(cash sale)</span>@endif</td>
                                <td style="padding:4px 6px;text-align:right">{{ $row['items'] }}</td>
                                <td style="padding:4px 6px;text-align:right">{{ $row['file_total'] }}</td>
                                <td style="padding:4px 6px;text-align:right">{{ $row['total'] }}</td>
                                <td style="padding:4px 6px;white-space:nowrap">{{ $row['status'] }}</td>
                                <td style="padding:4px 6px;{{ $row['ok'] || $row['existing'] ? 'color:#b45309' : 'color:#dc2626' }}">{{ $row['notes'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($import->status === 'validated')
                @php($ready = (int) ($s['valid'] ?? 0))
                <div style="margin-top:16px">
                    @if ($ready > 0)
                        <x-filament::button wire:click="importNow" icon="heroicon-o-check" color="success">
                            Import {{ $ready }} {{ $ready === 1 ? 'bill' : 'bills' }}
                        </x-filament::button>
                    @else
                        <p style="font-size:14px;color:#b45309">No bill in this file can be imported. See the notes above.</p>
                    @endif
                </div>
            @elseif ($import->status === 'committed')
                <p style="margin-top:12px;font-size:14px;font-weight:600">{{ \App\Filament\App\Pages\ImportSalesXml::resultLine($s) }}</p>
                {{-- Bills that looked fine in the preview but could not be saved. --}}
                @php($readyRows = collect($s['preview'] ?? [])->where('ok', true)->pluck('row')->all())
                @foreach ($import->errors ?? [] as $err)
                    @if (in_array($err['row'] ?? 0, $readyRows, true))
                        <p style="font-size:13px;color:#dc2626">Bill {{ $err['column'] }}: {{ $err['message'] }}</p>
                    @endif
                @endforeach
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
