<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Models\SharedLink;
use App\Models\Voucher;
use Illuminate\Support\Str;

/**
 * Pay page of a bill (module 33): /billing/pay/{token} shows what is still due with a UPI button and QR, and links
 * the bill PDF. It uses the share-link token of module 19, so the same token also opens /billing/s/{token}.
 */
final class PayLinks
{
    public const DAYS = 30;

    public function token(Voucher $voucher): string
    {
        $link = SharedLink::query()->where('voucher_id', $voucher->id)->whereNull('revoked_at')
            ->where('expires_at', '>', now()->addDays(7))->latest('id')->first();

        $link ??= SharedLink::query()->create([
            'voucher_id' => $voucher->id, 'token' => Str::random(48), 'expires_at' => now()->addDays(self::DAYS),
        ]);

        return $link->token;
    }

    public function url(Voucher $voucher): string
    {
        return route('pay.show', ['token' => $this->token($voucher)]);
    }
}
