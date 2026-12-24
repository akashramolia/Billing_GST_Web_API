<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Gst\GstinValidator;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Fills the PAN field from the GSTIN as it is typed or pasted (characters 3 to 12 of a GSTIN
 * are the PAN). Only a new, valid GSTIN fills it, so a PAN typed by hand stays until the
 * GSTIN itself changes. The server does the same when PAN is left empty (module 03, 05).
 */
final class GstinPan
{
    public static function field(TextInput $gstin, string $panField = 'pan'): TextInput
    {
        return $gstin->live(debounce: 500)
            ->hintAction(GstinFetchAction::make())
            ->afterStateUpdated(function (Set $set, ?string $state, ?string $old) use ($panField) {
                $pan = self::panFor($state, $old);
                if ($pan !== null) {
                    $set($panField, $pan);
                }
            });
    }

    /** The PAN to put in the PAN field, or null to leave the field as it is. */
    public static function panFor(?string $gstin, ?string $previous): ?string
    {
        $new = GstinValidator::normalize($gstin);
        if ($new === null || $new === GstinValidator::normalize($previous) || GstinValidator::errors($new) !== []) {
            return null;
        }

        return GstinValidator::panFrom($new);
    }
}
