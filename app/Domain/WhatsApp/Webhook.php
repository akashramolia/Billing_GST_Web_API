<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Events Meta posts to the webhook (module 33): customers' messages go to the Bot, delivery statuses update the log.
 * Meta can post the same event more than once, so each message is handled once.
 */
final class Webhook
{
    public function __construct(private readonly Channels $channels, private readonly Bot $bot) {}

    /** Checks Meta's X-Hub-Signature-256 header: HMAC-SHA256 of the raw body with the app secret. */
    public static function signatureValid(string $body, ?string $header, string $secret): bool
    {
        if ($header === null || ! str_starts_with($header, 'sha256=') || $secret === '') {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $header);
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return;
        }
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $this->status((array) $status);
                }
                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->message($phoneNumberId, (array) $message);
                }
            }
        }
    }

    /** @param array<string, mixed> $status */
    private function status(array $status): void
    {
        $id = (string) ($status['id'] ?? '');
        $new = (string) ($status['status'] ?? '');
        if ($id === '' || ! in_array($new, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }
        $row = WhatsAppMessage::query()->withoutGlobalScope('company')->where('wa_message_id', $id)->first();
        if ($row === null) {
            return;
        }
        if ($new === 'failed') {
            $error = (array) ($status['errors'][0] ?? []);
            $row->forceFill(['status' => 'failed', 'error' => mb_substr(trim(($error['title'] ?? 'Not delivered').'. '.($error['error_data']['details'] ?? $error['message'] ?? '')), 0, 500)]);
        } elseif (WhatsAppMessage::ORDER[$new] > (WhatsAppMessage::ORDER[$row->status] ?? 0)) {
            $row->status = $new;
            $at = isset($status['timestamp']) ? now()->setTimestamp((int) $status['timestamp']) : now();
            if ($new === 'delivered' || $new === 'read') {
                $row->delivered_at ??= $at;
            }
            if ($new === 'read') {
                $row->read_at = $at;
            }
        }
        $row->save();
    }

    /** @param array<string, mixed> $message */
    private function message(string $phoneNumberId, array $message): void
    {
        $id = (string) ($message['id'] ?? '');
        $from = (string) ($message['from'] ?? '');
        if ($id === '' || $from === '' || ! Cache::add('whatsapp:in:'.$id, true, now()->addDay())) {
            return;
        }
        $channel = $this->channels->byPhoneNumberId($phoneNumberId);
        if ($channel === null) {
            Log::info('WhatsApp message for an unknown number', ['phone_number_id' => $phoneNumberId]);

            return;
        }
        $text = match ($message['type'] ?? null) {
            'text' => (string) ($message['text']['body'] ?? ''),
            'button' => (string) ($message['button']['text'] ?? ''),
            // A tapped menu row comes back with the id the bot gave it (BILL, BALANCE, 2…).
            'interactive' => (string) ($message['interactive']['list_reply']['id'] ?? $message['interactive']['button_reply']['id'] ?? ''),
            default => '', // a photo, voice note, sticker…: answered with the menu
        };
        $this->bot->handle($channel, $from, $id, $text);
    }
}
