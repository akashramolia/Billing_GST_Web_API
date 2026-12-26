<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Calls to Meta's WhatsApp Cloud API (Graph API). Each method returns Meta's message id or media id. */
final class GraphClient
{
    /**
     * @param  list<array<string, mixed>>  $components
     */
    public function template(Channel $channel, string $to, string $name, string $language, array $components): string
    {
        return $this->message($channel, $to, 'template', [
            'name' => $name,
            'language' => ['code' => $language],
            'components' => $components,
        ]);
    }

    public function text(Channel $channel, string $to, string $body): string
    {
        return $this->message($channel, $to, 'text', ['preview_url' => true, 'body' => mb_substr($body, 0, 4096)]);
    }

    /**
     * A list the customer taps instead of typing (up to 10 rows). The tapped row comes back with its id.
     *
     * @param  list<array{id: string, title: string, description: string}>  $rows
     */
    public function menu(Channel $channel, string $to, string $body, string $button, array $rows): string
    {
        return $this->message($channel, $to, 'interactive', [
            'type' => 'list',
            'body' => ['text' => mb_substr($body, 0, 1024)],
            'action' => [
                'button' => mb_substr($button, 0, 20),
                'sections' => [['title' => 'Options', 'rows' => array_map(fn (array $r): array => [
                    'id' => mb_substr($r['id'], 0, 200), 'title' => mb_substr($r['title'], 0, 24), 'description' => mb_substr($r['description'], 0, 72),
                ], array_slice($rows, 0, 10))]],
            ],
        ]);
    }

    public function document(Channel $channel, string $to, string $mediaId, string $filename, ?string $caption = null): string
    {
        return $this->message($channel, $to, 'document', array_filter(['id' => $mediaId, 'filename' => $filename, 'caption' => $caption]));
    }

    /** Uploads a file to Meta (kept there 30 days) and returns its media id. */
    public function upload(Channel $channel, string $bytes, string $filename, string $mime = 'application/pdf'): string
    {
        $response = $this->call(fn (): Response => $this->http($channel)
            ->attach('file', $bytes, $filename, ['Content-Type' => $mime])
            ->post($channel->phoneNumberId.'/media', ['messaging_product' => 'whatsapp', 'type' => $mime]));

        return (string) $response->json('id');
    }

    /** @param array<string, mixed> $payload */
    private function message(Channel $channel, string $to, string $type, array $payload): string
    {
        $response = $this->call(fn (): Response => $this->http($channel)->asJson()->post($channel->phoneNumberId.'/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => $type,
            $type => $payload,
        ]));

        return (string) $response->json('messages.0.id');
    }

    /** @param callable(): Response $send */
    private function call(callable $send): Response
    {
        try {
            $response = $send();
        } catch (ConnectionException $e) {
            throw WhatsAppException::meta('could not reach WhatsApp ('.$e->getMessage().')');
        }
        if ($response->failed()) {
            $error = $response->json('error');
            $message = is_array($error) ? (string) ($error['error_data']['details'] ?? $error['message'] ?? 'unknown error') : 'HTTP '.$response->status();

            throw WhatsAppException::meta($message, is_array($error) ? (int) ($error['code'] ?? 0) : 0);
        }

        return $response;
    }

    private function http(Channel $channel): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('whatsapp.graph_url'), '/').'/'.config('whatsapp.graph_version').'/')
            ->withToken($channel->accessToken)
            ->acceptJson()
            ->timeout(20)
            ->retry(2, 500, fn ($e): bool => $e instanceof ConnectionException, throw: false);
    }
}
