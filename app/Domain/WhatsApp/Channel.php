<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

/** A WhatsApp number that can send: Aristo's shared number or one business's own number (module 33). */
final readonly class Channel
{
    public function __construct(
        public string $phoneNumberId,
        public string $accessToken,
        /** null = the shared number; otherwise the only company that may use it. */
        public ?int $ownerCompanyId = null,
        public ?string $displayPhone = null,
    ) {}

    public function isShared(): bool
    {
        return $this->ownerCompanyId === null;
    }
}
