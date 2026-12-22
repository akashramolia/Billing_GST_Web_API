{{-- Typeable date field (App\Filament\App\Support\DateInput, T-148). The Alpine logic is aristoDateInput in date-input-script. --}}
@php
    $statePath = $getStatePath();
    $id = $getId();
    $disabled = $isDisabled();
    $hasServerError = $errors->has($statePath);
    $accessibility = collect($field->getAccessibilityAttributes())->filter()->all();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-data="aristoDateInput({ state: $wire.$entangle(@js($statePath), @js($field->isLive())) })"
        x-on:focus-input.stop="$refs.text.focus()"
        style="position: relative"
    >
        <x-filament::input.wrapper
            :disabled="$disabled"
            :alpine-valid="'! error && ' . ($hasServerError ? 'false' : 'true')"
        >
            <div style="display: flex; align-items: center">
                <input
                    x-ref="text"
                    x-model="text"
                    x-on:input="onInput()"
                    x-on:blur="commit()"
                    x-on:keydown.enter="commit()"
                    type="text"
                    inputmode="numeric"
                    autocomplete="off"
                    maxlength="10"
                    id="{{ $id }}"
                    placeholder="{{ $getPlaceholder() }}"
                    @disabled($disabled)
                    @required($isRequired() && ! $disabled)
                    @foreach ($accessibility as $attribute => $value)
                        {{ $attribute }}="{{ $value }}"
                    @endforeach
                    class="fi-input"
                    style="flex: 1 1 auto; min-width: 0"
                />

                <x-filament::icon-button
                    :icon="\Filament\Support\Icons\Heroicon::CalendarDays"
                    color="gray"
                    label="Pick from calendar"
                    :disabled="$disabled"
                    x-on:click="openCalendar()"
                    tabindex="-1"
                    style="margin-inline-end: 0.375rem"
                />
            </div>
        </x-filament::input.wrapper>

        {{-- The browser's own calendar, opened by the button. Kept out of sight and out of the tab order. --}}
        <input
            x-ref="picker"
            x-on:change="picked($event.target.value)"
            type="date"
            tabindex="-1"
            aria-hidden="true"
            style="position: absolute; left: 0; bottom: 0; width: 1px; height: 1px; opacity: 0; pointer-events: none; border: 0; padding: 0"
        />

        <p
            x-show="error && {{ $hasServerError ? 'false' : 'true' }}"
            x-text="error"
            x-cloak
            role="alert"
            class="fi-fo-field-wrp-error-message"
            style="margin-top: 0.25rem"
        ></p>
    </div>
</x-dynamic-component>
