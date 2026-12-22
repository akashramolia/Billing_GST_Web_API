<?php

declare(strict_types=1);

use App\Filament\App\Support\DateInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

it('reads dates typed day first', function (string $typed, string $expected) {
    expect(DateInput::parse($typed, CarbonImmutable::parse('2026-12-22')))->toBe($expected);
})->with([
    'dashes' => ['05-01-2026', '2026-01-05'],
    'slashes' => ['05/01/2026', '2026-01-05'],
    'dots' => ['05.01.2026', '2026-01-05'],
    'spaces' => ['5 1 2026', '2026-01-05'],
    'single digits' => ['5-1-2026', '2026-01-05'],
    'two digit year' => ['05-01-26', '2026-01-05'],
    'digits only' => ['05012026', '2026-01-05'],
    'six digits' => ['050126', '2026-01-05'],
    'day and month only' => ['31-3', '2026-03-31'],
    'padded' => ['  22-12-2026 ', '2026-12-22'],
    'leap day' => ['29-02-2028', '2028-02-29'],
    'stored date' => ['2026-01-05', '2026-01-05'],
    'stored date time' => ['2026-01-05 00:00:00', '2026-01-05'],
]);

it('refuses text that is not a real date', function (?string $typed) {
    expect(DateInput::parse($typed))->toBeNull();
})->with([
    'empty' => [''],
    'null' => [null],
    'no leap day' => ['29-02-2026'],
    'day 31 in a 30 day month' => ['31-04-2026'],
    'month 13' => ['05-13-2026'],
    'day 0' => ['00-01-2026'],
    'month first (US)' => ['12/31/2026'],
    'half typed' => ['05-01-202'],
    'letters' => ['tomorrow'],
    'year too far' => ['01-01-2300'],
]);

it('stores Y-m-d for a date, a date-time or typed text, and leaves wrong text for validation', function () {
    expect(DateInput::normalize(Carbon::parse('2026-04-01 13:45:00')))->toBe('2026-04-01')
        ->and(DateInput::normalize(new DateTimeImmutable('2027-03-31')))->toBe('2027-03-31')
        ->and(DateInput::normalize('01/04/2026'))->toBe('2026-04-01')
        ->and(DateInput::normalize(''))->toBeNull()
        ->and(DateInput::normalize(null))->toBeNull()
        ->and(DateInput::normalize('31-02-2026'))->toBe('31-02-2026');
});

it('rejects a wrong date with a message that says how to type it', function () {
    $validator = validator(['date' => '31-02-2026'], ['date' => 'date_format:Y-m-d'], ['date.date_format' => DateInput::INVALID_MESSAGE]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('date'))->toBe(DateInput::INVALID_MESSAGE);
});

it('casts state to Y-m-d and hides a wrong date from the page', function () {
    $casts = DateInput::make('date')->getDefaultStateCasts();
    $cast = end($casts);

    expect($cast->set(Carbon::parse('2026-04-01')))->toBe('2026-04-01')
        ->and($cast->set('5/1/26'))->toBe('2026-01-05')
        ->and($cast->set('31-02-2026'))->toBe('31-02-2026')
        ->and($cast->get('31-02-2026'))->toBeNull()
        ->and($cast->get('2026-01-05'))->toBe('2026-01-05');
});

it('normalizes typed text before validation', function () {
    $field = DateInput::make('date');

    expect($field->mutateStateForValidation('05-01-2026'))->toBe('2026-01-05')
        ->and($field->mutateStateForValidation('31-02-2026'))->toBe('31-02-2026');
});
