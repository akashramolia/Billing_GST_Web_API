<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Business-rule failure. Rendered as HTTP 422 with a machine `code` (modules/22-rest-api.md §2).
 */
class DomainException extends \RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(string $message, public readonly string $errorCode = 'VALIDATION_FAILED', public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function unbalanced(string $dr, string $cr): self
    {
        return new self("Debit and credit totals do not match: Dr {$dr} / Cr {$cr}.", 'UNBALANCED_VOUCHER');
    }

    public static function fyLocked(string $label): self
    {
        return new self("Financial year {$label} is locked.", 'FY_LOCKED');
    }

    public static function monthLocked(string $month, bool $canUnlock = false): self
    {
        return new self("{$month} is locked. Bills in this month can't be added or changed until ".($canUnlock ? 'you unlock it.' : 'an admin unlocks it.'), 'MONTH_LOCKED');
    }

    public static function fyNotFound(string $date): self
    {
        return new self("No financial year exists for {$date}. Create it first.", 'FY_NOT_FOUND');
    }

    public static function insufficientStock(string $product, string $available): self
    {
        return new self("Insufficient stock for {$product}: available {$available}.", 'INSUFFICIENT_STOCK');
    }
}
