<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-cloud-arrow-up">
        <x-slot name="heading">Automatic daily backup</x-slot>
        All your data is backed up on our server every day. To restore, contact support at {{ config('billing.support_email') }}.
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Company data downloads</x-slot>
        <x-slot name="description">
            A ZIP with one Excel file for each kind of record (groups, ledgers, products, vouchers, voucher lines, ledger entries and more) and the company details. Each link works for 24 hours. Every report can also be exported to PDF or Excel from Reports.
        </x-slot>
        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
