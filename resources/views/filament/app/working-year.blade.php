@php($year = \App\Filament\App\Support\WorkingYear::get())
@if ($year)
    <div x-show="$store.sidebar.isOpen" style="padding: 0 0.75rem 0.25rem; font-size: 0.75rem; opacity: 0.7;" title="Change it from your profile menu: Financial year">
        Financial year {{ $year->label }}
    </div>
@endif
