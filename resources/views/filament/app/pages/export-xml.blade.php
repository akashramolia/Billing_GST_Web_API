<x-filament-panels::page>
    <form wire:submit="download">
        {{ $this->form }}
        <div style="margin-top:16px">
            <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray">Download XML</x-filament::button>
        </div>
        <p style="margin-top:12px;font-size:13px;color:#6b7280">The file is in the layout Tally imports. Cancelled entries are left out. Import it into Aristo from Import XML.</p>
    </form>
</x-filament-panels::page>
