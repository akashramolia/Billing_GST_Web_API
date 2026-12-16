{{-- Voucher history (audit trail): who created, edited or cancelled the voucher, and when. Same data as the app's History tab. --}}
@php
    /** @var \Illuminate\Support\Collection<int, \Spatie\Activitylog\Models\Activity> $entries */
    $labels = ['created' => 'Created', 'updated' => 'Edited', 'cancelled' => 'Cancelled', 'deleted' => 'Deleted'];
@endphp
@if ($entries->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No history yet.</p>
@else
    <ol class="space-y-3">
        @foreach ($entries as $entry)
            @php
                $changed = array_keys(array_diff_assoc(
                    array_map('strval', array_filter((array) ($entry->properties['attributes'] ?? []), 'is_scalar')),
                    array_map('strval', array_filter((array) ($entry->properties['old'] ?? []), 'is_scalar')),
                ));
                $changed = array_values(array_diff($changed, ['updated_at', 'created_at']));
            @endphp
            <li class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                <div class="font-medium">{{ $labels[$entry->event] ?? ucfirst((string) ($entry->event ?: $entry->description)) }}</div>
                <div class="text-gray-500 dark:text-gray-400">
                    {{ $entry->causer?->getAttribute('name') ?? 'System' }} · {{ $entry->created_at?->format('d-m-Y h:i A') }}
                </div>
                @if ($entry->event === 'updated' && $changed !== [])
                    <div class="mt-1 text-gray-600 dark:text-gray-300">Changed: {{ implode(', ', array_map(fn ($f) => str_replace('_', ' ', $f), array_slice($changed, 0, 8))) }}</div>
                @endif
            </li>
        @endforeach
    </ol>
@endif
