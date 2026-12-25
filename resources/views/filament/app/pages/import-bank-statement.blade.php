@php
    use App\Models\BankStatement;
    use App\Models\BankStatementLine;
    use App\Support\Money;
    $statement = $this->statement();
@endphp
<x-filament-panels::page>
    <style>
        .bsi { --line: #e5e7eb; --mut: #64748b; --soft: #F1F3FA; --p: #1B27C1; font-size: 13px; }
        html.dark .bsi { --line: rgba(255,255,255,.12); --mut: #a3a3a3; --soft: #262626; --p: #8A93FF; }
        .bsi-scroll { overflow: auto; max-height: calc(100vh - 260px); border: 1px solid var(--line); border-radius: 10px; }
        .bsi table { width: 100%; border-collapse: separate; border-spacing: 0; font-variant-numeric: tabular-nums; }
        .bsi th { position: sticky; top: 0; z-index: 1; background: var(--soft); color: var(--mut); font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; text-align: left; padding: 9px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .bsi td { padding: 7px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
        .bsi tfoot td { position: sticky; bottom: 0; background: var(--soft); font-weight: 700; border-top: 1px solid var(--line); }
        .bsi .n { text-align: right; white-space: nowrap; }
        .bsi .one { white-space: nowrap; }
        .bsi .mut { color: var(--mut); }
        .bsi .text { min-width: 220px; overflow-wrap: anywhere; }
        .bsi .warn { color: #b45309; }
        .bsi .bad { color: #dc2626; }
        .bsi .good { color: #15803d; }
        html.dark .bsi .warn { color: #fbbf24; } html.dark .bsi .bad { color: #f87171; } html.dark .bsi .good { color: #4ade80; }
        .bsi input[type=text], .bsi input[type=password] { border: 1px solid var(--line); border-radius: 8px; padding: 6px 9px; font-size: 13px; background: transparent; width: 100%; }
        .bsi .led { min-width: 190px; }
        .bsi a, .bsi .lnk { color: var(--p); font-weight: 600; }
        .bsi p { margin: 0 0 8px; font-size: 14px; }
        .bsi-bar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 14px; }
    </style>

    @if ($statement === null)
        <form wire:submit="check">
            {{ $this->form }}
            <div style="margin-top:16px">
                <x-filament::button type="submit" icon="heroicon-o-document-magnifying-glass">Read statement</x-filament::button>
            </div>
        </form>

        @php($earlier = $this->earlier())
        @if ($earlier->isNotEmpty())
            <x-filament::section>
                <x-slot name="heading">Earlier statements</x-slot>
                <div class="bsi"><div class="bsi-scroll"><table>
                    <thead><tr><th>Bank account</th><th>Period</th><th>File</th><th class="n">Entries</th><th class="n">Saved</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($earlier as $s)
                            <tr wire:key="s{{ $s->id }}">
                                <td>{{ $s->ledger?->name }}</td>
                                <td class="one">{{ $s->from_date ? $s->from_date->format('d-m-Y').' to '.$s->to_date?->format('d-m-Y') : 'Waiting for its password' }}</td>
                                <td class="text">{{ $s->file_name }}</td>
                                <td class="n">{{ $s->getAttribute('lines_count') }}</td>
                                <td class="n">{{ $s->getAttribute('saved_count') }}</td>
                                <td class="n"><button type="button" class="lnk" wire:click="open({{ $s->id }})">Open</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><td colspan="3">Total</td><td class="n">{{ $earlier->sum('lines_count') }}</td><td class="n">{{ $earlier->sum('saved_count') }}</td><td></td></tr></tfoot>
                </table></div></div>
            </x-filament::section>
        @endif
    @elseif ($statement->status === BankStatement::LOCKED)
        <x-filament::section>
            <x-slot name="heading">This PDF needs its password</x-slot>
            <form wire:submit="openWithPassword" class="bsi" style="max-width:420px">
                <p>{{ $statement->file_name }} is password protected and could not be opened automatically. Enter the password your bank gave for it. Next time, statements of {{ $statement->ledger?->name }} will open by themselves.</p>
                <label for="pdf-password" style="font-weight:600;display:block;margin-bottom:4px">PDF password</label>
                <div x-data="{ show: false }">
                    <input id="pdf-password" type="password" x-bind:type="show ? 'text' : 'password'" wire:model="password" autocomplete="new-password" autocapitalize="off" spellcheck="false" autofocus>
                    <label style="display:flex;gap:6px;align-items:center;margin-top:6px"><input type="checkbox" x-model="show"> Show password</label>
                </div>
                @if ($passwordError !== '')
                    <div class="bad" style="margin-top:6px">{{ $passwordError }}</div>
                @endif
                <div class="bsi-bar">
                    <x-filament::button type="submit" icon="heroicon-o-lock-open">Open PDF</x-filament::button>
                    <x-filament::button color="gray" wire:click="discard">Choose another file</x-filament::button>
                </div>
            </form>
        </x-filament::section>
    @else
        @php($lines = $this->lines($statement))
        @php($f = $this->figures($lines))
        @php($shown = $this->found($lines))
        @php($sum = $shown->count() === $lines->count() ? $f : $this->figures($shown))
        @php($pickable = $shown->filter(fn ($l) => $l->status !== BankStatementLine::DUPLICATE && ($l->status !== BankStatementLine::IMPORTED || $l->voucher))->pluck('id')->map(fn ($id) => (string) $id)->values())
        <x-filament::section>
            <x-slot name="heading">{{ $statement->ledger?->name }} · {{ $statement->from_date?->format('d-m-Y') }} to {{ $statement->to_date?->format('d-m-Y') }}</x-slot>
            <x-slot name="description">{{ count($lines) }} {{ count($lines) === 1 ? 'entry' : 'entries' }}@if ($f['in_books'] > 0) · {{ $f['in_books'] }} already in your books @endif @if ($statement->opening !== null) · opening {{ Money::format($statement->opening) }} @endif @if ($statement->closing !== null) · closing {{ Money::format($statement->closing) }} @endif</x-slot>
            <div class="bsi">
                @if ($statement->account_mismatch)
                    <p class="bad">The account number on this statement is not the one saved on {{ $statement->ledger?->name }}. Check that you chose the right bank account.</p>
                @endif
                @if ($f['unproved'] > 0)
                    <p class="warn">{{ $f['unproved'] }} {{ $f['unproved'] === 1 ? 'entry does' : 'entries do' }} not agree with the balance printed beside {{ $f['unproved'] === 1 ? 'it' : 'them' }}. Compare the amounts marked "Check amount" with the PDF.</p>
                @endif
                @if ($f['ready'] > 0)
                    <p class="mut">Check the ledger of each entry, then save. To change many at once, search, select them and assign one ledger. Entries left without a ledger go to Suspense A/c, and you can move them later.</p>
                @endif
                <datalist id="bsi-ledgers">
                    @foreach ($this->ledgerNames($statement) as $name)<option value="{{ $name }}"></option>@endforeach
                </datalist>
                <div class="bsi-bar" style="margin:0 0 10px" x-data>
                    <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search name, amount, date, ledger…" aria-label="Search entries" style="width:300px">
                    @if (trim($search) !== '')<span class="mut">{{ $shown->count() }} of {{ count($lines) }} entries</span>@endif
                    <span x-cloak x-show="$wire.picked.length > 0" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                        <strong><span x-text="$wire.picked.length"></span> selected</strong>
                        <input type="text" list="bsi-ledgers" wire:model="head" wire:keydown.enter="assignHead" placeholder="Ledger for all selected" aria-label="Ledger for all selected" style="width:220px">
                        <x-filament::button size="sm" wire:click="assignHead">Assign ledger</x-filament::button>
                        @if ($statement->status !== BankStatement::DONE)
                            <x-filament::button size="sm" color="gray" wire:click="choosePicked(false)">Don't save</x-filament::button>
                            <x-filament::button size="sm" color="gray" wire:click="choosePicked(true)">Save these</x-filament::button>
                        @endif
                    </span>
                </div>
                <div class="bsi-scroll"><table>
                    <thead><tr><th x-data="{ ids: @js($pickable) }" wire:key="all-{{ md5($pickable->implode(',')) }}"><input type="checkbox" aria-label="Select all shown" title="Select all shown" x-bind:checked="ids.length > 0 && $wire.picked.length >= ids.length" x-on:change="$wire.picked = $event.target.checked ? [...ids] : []"></th><th>Date</th><th>Particulars</th><th class="n">Withdrawal</th><th class="n">Deposit</th><th class="n">Balance</th><th>Ledger</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($shown as $l)
                            @php($open = ! in_array($l->status, [BankStatementLine::IMPORTED, BankStatementLine::DUPLICATE], true))
                            <tr wire:key="l{{ $l->id }}">
                                <td>@if ($pickable->contains((string) $l->id))<input type="checkbox" aria-label="Select this entry" value="{{ $l->id }}" wire:model="picked">@endif</td>
                                <td class="one">{{ $l->date->format('d-m-Y') }}</td>
                                <td class="text">{{ $l->narration }}@if ($l->reference)<div class="mut">Ref {{ $l->reference }}</div>@endif</td>
                                <td class="n">{{ $l->isDeposit() ? '' : Money::format($l->withdrawal) }}</td>
                                <td class="n">{{ $l->isDeposit() ? Money::format($l->deposit) : '' }}</td>
                                <td class="n mut">{{ $l->balance !== null ? Money::format($l->balance) : '' }}</td>
                                <td class="led">
                                    @if ($open && $l->selected)
                                        <input type="text" list="bsi-ledgers" placeholder="Suspense A/c" aria-label="Ledger" wire:key="i{{ $l->id }}-{{ $l->counter_ledger_id }}" value="{{ $l->counterLedger?->name }}" wire:change="setLedger({{ $l->id }}, $event.target.value)">
                                    @elseif ($l->status === BankStatementLine::IMPORTED)
                                        {{ $l->counterLedger?->name ?? 'Suspense A/c' }}
                                    @endif
                                </td>
                                <td class="one">
                                    @if ($l->status === BankStatementLine::IMPORTED)
                                        <span class="good">Saved</span>@if ($l->voucher)<br><a href="{{ $this->voucherUrl($l) }}">{{ $l->voucher->voucher_number }}</a>@else <span class="mut">(deleted later)</span>@endif
                                        @if ($l->error)<span class="bad" style="white-space:normal;display:block;min-width:160px">{{ $l->error }}</span>@endif
                                    @elseif ($l->voucher)
                                        <span class="mut">In books</span><br><a href="{{ $this->voucherUrl($l) }}">{{ $l->voucher->voucher_number }}</a>
                                    @elseif (! $l->selected)
                                        <span class="mut">Won't be saved</span>
                                    @elseif ($l->error)
                                        <span class="bad" style="white-space:normal;display:block;min-width:160px">{{ $l->error }}</span>
                                    @elseif ($l->balance_ok === false)
                                        <span class="warn">Check amount</span>
                                    @else
                                        New
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        @if ($shown->isEmpty())<tr><td></td><td colspan="7" class="mut">Nothing matches your search.</td></tr>@endif
                    </tbody>
                    <tfoot><tr><td></td><td colspan="2">Total</td><td class="n">{{ Money::format($sum['withdrawal']) }}</td><td class="n">{{ Money::format($sum['deposit']) }}</td><td></td><td></td><td></td></tr></tfoot>
                </table></div>
                <div class="bsi-bar">
                    @if ($f['ready'] > 0)
                        <x-filament::button wire:click="importNow" icon="heroicon-o-check" color="success">Save {{ $f['ready'] }} {{ $f['ready'] === 1 ? 'entry' : 'entries' }} in Bank Book</x-filament::button>
                        @if ($f['blank'] > 0)<span class="mut">{{ $f['blank'] }} without a ledger</span>@endif
                    @endif
                    <x-filament::button color="gray" wire:click="close">Import another statement</x-filament::button>
                    <a href="{{ \App\Filament\App\Pages\BankBook::getUrl(['ledger_id' => $statement->ledger_id]) }}">Open Bank Book</a>
                </div>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
