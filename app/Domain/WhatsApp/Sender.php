<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Models\Company;
use App\Models\WhatsAppMessage;
use App\Support\Tenancy\CurrentCompany;

/**
 * Sends one message and writes it to the company's WhatsApp log (module 33). While WHATSAPP_ALLOWED_NUMBERS is set,
 * only those numbers get messages; the rest are logged as "Not sent", so real customers get nothing during tests.
 */
final class Sender
{
    public function __construct(private readonly CurrentCompany $current) {}

    public static function allowed(string $waNumber): bool
    {
        $list = (array) config('whatsapp.allowed_numbers');
        if ($list === []) {
            return true;
        }

        return in_array($waNumber, array_filter(array_map(fn ($n): ?string => Phone::wa((string) $n), $list)), true);
    }

    /**
     * @param  callable(string): string  $send  gets the number, sends, returns Meta's message id
     * @param  array<string, mixed>  $log  ledger_id, voucher_id, user_id, template, body, reminder_key
     */
    public function send(Company $company, string $waNumber, string $kind, callable $send, array $log = []): WhatsAppMessage
    {
        return $this->current->runAs($company, function () use ($waNumber, $kind, $send, $log): WhatsAppMessage {
            $row = new WhatsAppMessage(['direction' => 'out', 'kind' => $kind, 'phone' => $waNumber] + array_intersect_key($log, array_flip([
                'ledger_id', 'voucher_id', 'user_id', 'template', 'body', 'reminder_key',
            ])));
            if (isset($row->body)) {
                $row->body = mb_substr((string) $row->body, 0, 1000);
            }
            if (! self::allowed($waNumber)) {
                $row->forceFill(['status' => 'skipped', 'error' => 'Only the test numbers in WHATSAPP_ALLOWED_NUMBERS get messages on this server.'])->save();

                return $row;
            }
            try {
                $row->forceFill(['wa_message_id' => $send($waNumber), 'status' => 'sent']);
            } catch (WhatsAppException $e) {
                $row->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            }
            $row->save();

            return $row;
        });
    }

    /** A message from a customer, kept in the log of the business it reached. */
    public function received(Company $company, string $waNumber, ?int $ledgerId, string $waMessageId, string $text): void
    {
        $this->current->runAs($company, fn () => WhatsAppMessage::query()->firstOrCreate(['wa_message_id' => $waMessageId], [
            'direction' => 'in', 'kind' => 'chat', 'phone' => $waNumber, 'ledger_id' => $ledgerId,
            'body' => mb_substr($text, 0, 1000), 'status' => 'received',
        ]));
    }
}
