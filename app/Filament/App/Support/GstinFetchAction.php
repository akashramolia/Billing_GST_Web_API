<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Lookup\GstinLookup;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * "Fetch details" link above a GSTIN field (T-222): fills the firm name (only when it is
 * empty), address, city, PIN code, state and PAN. Nothing is saved until the user presses Save.
 */
final class GstinFetchAction
{
    public static function make(): Action
    {
        return Action::make('fetchGstin')->label('Fetch details')
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->tooltip('Fill in the name and address from this GSTIN')
            ->visible(function (): bool {
                $user = auth()->user();

                return app(GstinLookup::class)->isAvailable($user instanceof User ? $user : null);
            })
            ->action(function (Get $get, Set $set): void {
                /** @var User $user */
                $user = auth()->user();
                try {
                    $details = app(GstinLookup::class)->fetch($get('gstin'), $user);
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();

                    return;
                }
                foreach (self::fill($details, $get('name')) as $field => $value) {
                    $set($field, $value);
                }
                self::notify($details);
            });
    }

    /**
     * The form fields to change. A blank answer never clears what is already typed.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public static function fill(array $details, ?string $currentName): array
    {
        $fields = array_intersect_key($details, array_flip(['gstin', 'name', 'address', 'city', 'pincode', 'state_id', 'pan']));
        if (trim((string) $currentName) !== '') {
            unset($fields['name']);
        }

        return array_filter($fields, fn (mixed $v) => $v !== null);
    }

    /** @param array<string, mixed> $details */
    private static function notify(array $details): void
    {
        $legal = $details['legal_name'] !== null ? 'Legal name: '.$details['legal_name'].'. ' : '';
        if ($details['is_active']) {
            Notification::make()->success()->title('Details filled from the GSTIN')->body($legal.'Check them before saving.')->send();

            return;
        }
        Notification::make()->warning()->persistent()->title('This GSTIN is not active: '.$details['status'])
            ->body($legal.'The details are filled in, but check with the party before billing.')->send();
    }
}
