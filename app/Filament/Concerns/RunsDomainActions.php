<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Domain\Exceptions\DomainException;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/** Turns business-rule failures into form errors (or a top-level message) on Filament pages. */
trait RunsDomainActions
{
    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function domain(callable $callback, string $prefix = 'data.'): mixed
    {
        try {
            return $callback();
        } catch (DomainException $e) {
            $messages = [];
            foreach ($e->errors as $field => $list) {
                $messages[$prefix.$field] = $list;
            }
            if ($messages === []) {
                $messages[$prefix.'_'] = [$e->getMessage()];
            }
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw ValidationException::withMessages($messages);
        }
    }
}
