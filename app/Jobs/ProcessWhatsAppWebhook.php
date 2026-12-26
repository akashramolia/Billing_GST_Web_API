<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\WhatsApp\Webhook;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/**
 * Handles one webhook post after Meta has had its 200 (dispatchAfterResponse), so replies go out at once without
 * a queue worker and Meta never waits on a PDF being made (module 33).
 */
final class ProcessWhatsAppWebhook
{
    use Dispatchable;

    /** @param array<string, mixed> $payload */
    public function __construct(public readonly array $payload) {}

    public function handle(Webhook $webhook): void
    {
        try {
            $webhook->handle($this->payload);
        } catch (\Throwable $e) {
            report($e);
            Log::warning('WhatsApp webhook could not be handled', ['error' => $e->getMessage()]);
        }
    }
}
