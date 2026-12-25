<x-filament-panels::page>
    <form wire:submit="download">
        {{ $this->form }}
        <div style="margin-top:16px">
            <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray">Download Excel</x-filament::button>
        </div>
        <p style="margin-top:12px;font-size:13px;color:#6b7280">The Clients, Suppliers, Ledgers and Products sheets have the columns that Data Import Excel reads.</p>
    </form>
</x-filament-panels::page>
