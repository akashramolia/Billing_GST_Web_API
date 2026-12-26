<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Domain\Exceptions\DomainException;

/** Meta refused a call, or WhatsApp is not set up for the company (module 33). */
final class WhatsAppException extends DomainException
{
    public static function notSetUp(): self
    {
        return new self('WhatsApp is not set up for this company yet. Open Other → WhatsApp to set it up.', 'WHATSAPP_NOT_SET_UP');
    }

    public static function meta(string $message, int $code = 0): self
    {
        return new self('WhatsApp did not accept the message: '.$message.($code !== 0 ? ' (code '.$code.')' : ''), 'WHATSAPP_ERROR');
    }
}
