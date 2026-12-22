<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Filament\Forms\Components\Concerns\HasPlaceholder;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

/**
 * Date field the user can type into (DD-MM-YYYY) or fill from the calendar button (T-148).
 * Filament's JavaScript date picker only lets people click a date, which is slow for
 * accountants who key in bills from paper. State is always "Y-m-d", like the native picker.
 *
 * Typing accepts the formats in parse(); the browser does the same parsing in
 * resources/views/filament/app/date-input-script.blade.php, and this class parses again on
 * the server so a typed value is never trusted as is.
 */
class DateInput extends Field
{
    use HasPlaceholder;

    protected string $view = 'filament.app.date-input';

    public const string INVALID_MESSAGE = 'Enter a real date as DD-MM-YYYY, for example 05-01-2026.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->placeholder('DD-MM-YYYY');
        $this->rule('date_format:Y-m-d');
        $this->validationMessages(['date_format' => self::INVALID_MESSAGE]);
    }

    /** @return array<StateCast> */
    public function getDefaultStateCasts(): array
    {
        return [
            ...parent::getDefaultStateCasts(),
            new class implements StateCast
            {
                // Read by the page (getState, table filters): a half-typed or wrong date reads as empty.
                public function get(mixed $state): mixed
                {
                    $state = DateInput::normalize($state);

                    return is_string($state) && DateInput::parse($state) === null ? null : $state;
                }

                public function set(mixed $state): mixed
                {
                    return DateInput::normalize($state);
                }
            },
        ];
    }

    /** Validation sees the raw typed text, so a wrong date fails date_format with INVALID_MESSAGE. */
    public function mutateStateForValidation(mixed $state): mixed
    {
        return parent::mutateStateForValidation(self::normalize($state));
    }

    /**
     * "Y-m-d" for a date, a stored date-time or a typed date. A value that is not a real
     * date is returned unchanged, so validation can reject it with a clear message.
     */
    public static function normalize(mixed $state): mixed
    {
        if ($state instanceof CarbonInterface || $state instanceof DateTimeInterface) {
            return $state->format('Y-m-d');
        }

        if (! is_string($state)) {
            return $state;
        }

        if (trim($state) === '') {
            return null;
        }

        return self::parse($state) ?? $state;
    }

    /**
     * Reads a date as people type it in India: day first.
     *  - "2026-01-05" or "2026-01-05 00:00:00" (stored form)
     *  - "5-1-2026", "05/01/2026", "05.01.2026", "5 1 2026"
     *  - two digit year: "05-01-26" is 2026
     *  - digits only: "05012026" or "050126"
     *  - day and month only: "5-1" is that day in the current year
     * Returns "Y-m-d", or null when it is not a real calendar date.
     */
    public static function parse(?string $text, ?CarbonInterface $today = null): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T][\d:.]+(?:Z|[+-]\d{2}:?\d{2})?)?$/', $text, $m)) {
            return self::build((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if (preg_match('/^\d{8}$/', $text)) {
            return self::build((int) substr($text, 4, 4), (int) substr($text, 2, 2), (int) substr($text, 0, 2));
        }

        if (preg_match('/^\d{6}$/', $text)) {
            return self::build(2000 + (int) substr($text, 4, 2), (int) substr($text, 2, 2), (int) substr($text, 0, 2));
        }

        if (preg_match('/^(\d{1,2})[-\/. ](\d{1,2})(?:[-\/. ](\d{2}|\d{4}))?$/', $text, $m)) {
            $year = match (true) {
                ! isset($m[3]) => (int) ($today ?? now())->format('Y'),
                strlen($m[3]) === 2 => 2000 + (int) $m[3],
                default => (int) $m[3],
            };

            return self::build($year, (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    private static function build(int $year, int $month, int $day): ?string
    {
        if ($year < 1900 || $year > 2199 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
