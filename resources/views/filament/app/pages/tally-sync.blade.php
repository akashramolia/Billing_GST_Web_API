@php
    use App\Models\TallyConnection as T;
    use App\Support\Money;
    $waiting = in_array($c->status, [T::OFF, T::CHOOSE, T::READING], true) || $code !== null;
    $cell = 'padding:8px';
    $right = 'padding:8px;text-align:right';
    $line = 'border-bottom:1px solid rgba(128,128,128,.2)';
    $ago = fn ($t) => $t === null ? 'Not yet' : $t->timezone(config('billing.timezone', 'Asia/Kolkata'))->format('d-m-Y h:i A');
@endphp
<x-filament-panels::page>
    <div @if ($waiting) wire:poll.5s @else wire:poll.30s @endif style="display:grid;gap:24px">

    @if ($code !== null)
        <x-filament::section>
            <x-slot name="heading">Code for the connector</x-slot>
            <div style="font-size:32px;font-weight:700;letter-spacing:4px;font-family:monospace">{{ $code }}</div>
            <p style="margin-top:8px;font-size:14px">Type it in the Aristo Tally Connector on the PC where Tally runs. It works once, until {{ $c->pair_code_expires_at?->timezone('Asia/Kolkata')->format('h:i A') }}.</p>
        </x-filament::section>
    @endif

    @if ($c->status === T::OFF)
        <x-filament::section>
            <x-slot name="heading">Connect Tally in three steps</x-slot>
            <ol style="display:grid;gap:20px;font-size:14px">
                <li>
                    <b>1. Install the connector on the PC where Tally runs</b>
                    <p style="margin:4px 0 10px">A small Windows program. It keeps Tally and Aristo in step while the PC is on, connected to the internet, and Tally is open.</p>
                    @if ($download)
                        <x-filament::button tag="a" :href="$download" color="gray" icon="heroicon-o-arrow-down-tray">Download for Windows</x-filament::button>
                    @else
                        <p style="margin:0">The download is being prepared. Please try again in a few minutes.</p>
                    @endif
                </li>
                <li>
                    <b>2. Let Tally answer the connector</b>
                    <p style="margin:4px 0 0">In TallyPrime press F1 (Help), then Settings, then Connectivity. Set "TallyPrime acts as" to Both and the port to 9000.</p>
                </li>
                <li>
                    <b>3. Type a code in the connector</b>
                    <p style="margin:4px 0 10px">The code tells the connector which business it works for.</p>
                    {{ $this->codeAction }}
                </li>
            </ol>
        </x-filament::section>
    @elseif ($c->status === T::CHOOSE)
        <x-filament::section>
            <x-slot name="heading">The connector is ready on {{ $c->device_name }}</x-slot>
            @if (($c->open_companies ?? []) === [])
                <p style="font-size:14px;margin-bottom:12px">Open your company in Tally on that PC. It shows up here within a minute.</p>
            @else
                <p style="font-size:14px;margin-bottom:12px">Open in Tally now: {{ collect($c->open_companies)->pluck('name')->join(', ') }}. Reading changes nothing. You see what was found before the sync starts.</p>
            @endif
            {{ $this->chooseAction }}
        </x-filament::section>
    @elseif ($c->status === T::READING)
        <x-filament::section>
            <x-slot name="heading">Reading {{ $c->tally_company }}</x-slot>
            <p style="font-size:14px">{{ $reading['done'] }} of {{ $reading['total'] }} parts read. Keep Tally open. Nothing is changed in Tally or in Aristo yet.</p>
            <div style="height:6px;border:1px solid rgba(128,128,128,.35);border-radius:4px;margin:12px 0;overflow:hidden"><div style="height:100%;background:#1B27C1;width:{{ $reading['total'] ? intdiv($reading['done'] * 100, $reading['total']) : 0 }}%"></div></div>
            @if ($c->problem)<p style="font-size:14px;color:#dc2626;margin-bottom:12px">{{ $c->problem }}</p>@endif
            @if (! $c->tallyIsOpen())<p style="font-size:14px;margin-bottom:12px">Waiting for the connector and Tally. Is the PC on and the company open?</p>@endif
            {{ $this->readAgainAction }}
        </x-filament::section>
    @elseif ($c->status === T::REVIEW)
        <x-filament::section>
            <x-slot name="heading">Check before the sync starts</x-slot>
            <x-slot name="description">Read from {{ $c->tally_company }}, entries from {{ $c->sync_from->format('d-m-Y') }} on. Nothing has been changed yet.</x-slot>
            <div style="display:grid;gap:24px;grid-template-columns:repeat(auto-fit,minmax(320px,1fr))">
                @foreach (['Comes from Tally to Aristo' => $found['tally'], 'Goes from Aristo to Tally' => $found['ours']] as $title => $rows)
                    <div style="overflow-x:auto">
                        <b style="font-size:14px">{{ $title }}</b>
                        <table style="width:100%;font-size:14px;border-collapse:collapse;margin-top:8px">
                            <thead><tr style="text-align:left;border-bottom:1px solid rgba(128,128,128,.35)"><th style="{{ $cell }}">Entries</th><th style="{{ $right }}">Number</th><th style="{{ $right }}">Amount</th></tr></thead>
                            <tbody>
                                @forelse ($rows as [$label, $n, $amount])
                                    <tr style="{{ $line }}"><td style="{{ $cell }}">{{ $label }}</td><td style="{{ $right }}">{{ $n }}</td><td style="{{ $right }}">{{ Money::format($amount) }}</td></tr>
                                @empty
                                    <tr style="{{ $line }}"><td style="{{ $cell }}" colspan="3">None</td></tr>
                                @endforelse
                            </tbody>
                            <tfoot><tr style="font-weight:700"><td style="{{ $cell }}">Total</td><td style="{{ $right }}">{{ array_sum(array_column($rows, 1)) }}</td><td style="{{ $right }}">{{ Money::format(Money::sum(array_column($rows, 2))) }}</td></tr></tfoot>
                        </table>
                    </div>
                @endforeach
            </div>
            <p style="font-size:14px;margin:16px 0">
                Also from Tally: @foreach ($found['masters'] as [$label, $n]){{ $n }} {{ mb_strtolower($label) }}{{ $loop->last ? '.' : ', ' }}@endforeach
                Names that are already in Aristo are joined, not made twice. A bill that is already in both is joined too.
            </p>
            <div style="display:flex;gap:12px;flex-wrap:wrap">{{ $this->startAction }} {{ $this->readAgainAction }}</div>
        </x-filament::section>
    @else
        <x-filament::section>
            <x-slot name="heading">{{ $c->tally_company }}</x-slot>
            @if ($c->problem)<p style="font-size:14px;color:#dc2626;margin-bottom:12px">{{ $c->problem }}</p>@endif
            <div style="display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));font-size:14px">
                <div><div style="opacity:.7">Sync</div><b>{{ $c->status === T::PAUSED ? 'Paused' : 'On' }}</b></div>
                <div><div style="opacity:.7">Connector ({{ $c->device_name }})</div><b>{{ $c->isOnline() ? 'Running' : 'Not running' }}</b></div>
                <div><div style="opacity:.7">Tally</div><b>{{ $c->tallyIsOpen() ? 'Open' : 'Not open' }}</b></div>
                <div><div style="opacity:.7">Tally last read</div><b>{{ $ago($c->last_read_at) }}</b></div>
                <div><div style="opacity:.7">In both, made in Tally</div><b>{{ $counts['from_tally'] }}</b></div>
                <div><div style="opacity:.7">In both, made in Aristo</div><b>{{ $counts['from_aristo'] }}</b></div>
                <div><div style="opacity:.7">On the way</div><b>{{ $counts['incoming'] + $counts['outgoing'] }}</b></div>
                <div><div style="opacity:.7">Needs attention</div><b @if ($counts['attention']) style="color:#b45309" @endif>{{ $counts['attention'] }}</b></div>
            </div>
            <p style="font-size:14px;margin-top:16px">Change each entry where it was made. Entries from Tally can only be opened and printed here; bills from Aristo go to Tally again each time you save them. Nothing is ever deleted by itself.</p>
        </x-filament::section>
        {{ $this->table }}
    @endif

    <p style="font-size:12px;opacity:.7">Tally and TallyPrime are trademarks of Tally Solutions Pvt. Ltd. Aristo is not connected with them.</p>
    </div>
    {{-- On a page with a table, Filament puts the dialogs next to the table; it is not there before the sync starts. --}}
    @if (! $c->isStarted())<x-filament-actions::modals />@endif
</x-filament-panels::page>
