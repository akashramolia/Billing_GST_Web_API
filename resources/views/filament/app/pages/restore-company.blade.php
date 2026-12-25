@php
    use App\Actions\Backup\RestoreActions;
    use Illuminate\Support\Carbon;
    $import = $this->getImport();
    $s = $import?->summary ?? [];
    $statuses = [RestoreActions::QUEUED => 'Waiting', RestoreActions::RUNNING => 'Restoring', RestoreActions::DONE => 'Restored', RestoreActions::FAILED => 'Failed'];
    $when = fn ($d) => $d ? Carbon::parse($d)->timezone(config('app.timezone'))->format('d-m-Y h:i A') : '';
@endphp
<x-filament-panels::page>
    <style>
        .rst { --line: #e5e7eb; --mut: #64748b; --soft: #F1F3FA; --p: #1B27C1; font-size: 14px; }
        html.dark .rst { --line: rgba(255,255,255,.12); --mut: #a3a3a3; --soft: #262626; --p: #8A93FF; }
        .rst dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 20px; margin: 0 0 16px; }
        .rst dt { color: var(--mut); } .rst dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
        .rst input { border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; background: transparent; width: 100%; max-width: 460px; font-size: 14px; }
        .rst label { display: block; font-weight: 600; margin-bottom: 6px; }
        .rst .mut { color: var(--mut); } .rst .bad { color: #dc2626; }
        .rst a { color: var(--p); font-weight: 600; }
        .rst-bar { display: flex; gap: 10px; margin-top: 16px; flex-wrap: wrap; align-items: center; }
        .rst table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .rst th { background: var(--soft); color: var(--mut); font-size: 11px; text-transform: uppercase; letter-spacing: .04em; text-align: left; padding: 9px 8px; }
        .rst td { padding: 8px; border-top: 1px solid var(--line); overflow-wrap: anywhere; }
        .rst .n { text-align: right; } .rst tfoot td { font-weight: 700; background: var(--soft); }
    </style>

    @if ($import === null)
        <x-filament::section>
            <x-slot name="description">The backup becomes a new company in your list. The companies you have now are not changed.</x-slot>
            <form wire:submit="check">
                {{ $this->form }}
                <div style="margin-top:16px"><x-filament::button type="submit" icon="heroicon-o-magnifying-glass">Check file</x-filament::button></div>
            </form>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">{{ ($s['kind'] ?? '') === 'year' ? 'Backup of financial year '.($s['year'] ?? '') : 'Backup of the whole company' }}</x-slot>
            <div class="rst" @if (in_array($import->status, [RestoreActions::QUEUED, RestoreActions::RUNNING], true)) wire:poll.5s @endif>
                <dl>
                    <dt>Company</dt><dd>{{ $s['company'] ?? '' }}@if (! empty($s['gstin'])) · {{ $s['gstin'] }}@endif</dd>
                    <dt>Backup made on</dt><dd>{{ $when($s['made_at'] ?? null) }}</dd>
                    <dt>In the file</dt><dd>{{ $s['vouchers'] ?? 0 }} vouchers, {{ $s['ledgers'] ?? 0 }} ledgers, {{ $s['products'] ?? 0 }} products</dd>
                </dl>
                @if ($import->status === RestoreActions::CHECKED)
                    <form wire:submit="restore">
                        <label for="rst-name">Name of the new company</label>
                        <input id="rst-name" type="text" maxlength="200" wire:model="name">
                        <div class="rst-bar">
                            <x-filament::button type="submit" icon="heroicon-o-arrow-uturn-left">Restore</x-filament::button>
                            <x-filament::button color="gray" outlined wire:click="another">Choose another file</x-filament::button>
                        </div>
                    </form>
                @elseif ($import->status === RestoreActions::DONE)
                    <p><b>{{ $s['name'] }}</b> is ready.</p>
                    <div class="rst-bar">
                        @if ($url = $this->newCompanyUrl($import))
                            <x-filament::button tag="a" :href="$url" icon="heroicon-o-arrow-right">Open the restored company</x-filament::button>
                        @endif
                        <x-filament::button color="gray" outlined wire:click="another">Restore another file</x-filament::button>
                    </div>
                @elseif ($import->status === RestoreActions::FAILED)
                    <p class="bad">{{ $import->errors[0] ?? 'The restore did not work.' }}</p>
                    <div class="rst-bar"><x-filament::button color="gray" outlined wire:click="another">Try again</x-filament::button></div>
                @else
                    <p>Restoring now. It starts within a minute; you can leave this page and come back.</p>
                @endif
            </div>
        </x-filament::section>
    @endif

    @php($earlier = $this->earlier())
    @if ($earlier->isNotEmpty())
        <x-filament::section>
            <x-slot name="heading">Earlier restores</x-slot>
            <div class="rst" style="overflow-x:auto"><table>
                <thead><tr><th>Date</th><th>New company</th><th>Backup</th><th class="n">Vouchers</th><th>Status</th></tr></thead>
                <tbody>
                    @foreach ($earlier as $e)
                        <tr wire:key="r{{ $e->id }}">
                            <td style="white-space:nowrap">{{ $when($e->created_at) }}</td>
                            <td>@if ($url = $this->newCompanyUrl($e))<a href="{{ $url }}">{{ $e->summary['name'] ?? '' }}</a>@else{{ $e->summary['name'] ?? '' }}@endif</td>
                            <td>{{ ($e->summary['kind'] ?? '') === 'year' ? 'Year '.$e->summary['year'] : 'Whole company' }}</td>
                            <td class="n">{{ $e->summary['vouchers'] ?? 0 }}</td>
                            <td>{{ $statuses[$e->status] ?? $e->status }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td colspan="3">Total: {{ $earlier->count() }}</td><td class="n">{{ $earlier->sum(fn ($e) => (int) ($e->summary['vouchers'] ?? 0)) }}</td><td></td></tr></tfoot>
            </table></div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
