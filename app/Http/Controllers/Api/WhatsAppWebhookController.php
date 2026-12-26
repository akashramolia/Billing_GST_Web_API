<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\Webhook;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Webhook for Meta's WhatsApp Cloud API (module 33): /billing/api/v1/whatsapp/webhook for Aristo's app,
 * /billing/api/v1/whatsapp/webhook/{key} for a business that uses its own Meta app.
 */
final class WhatsAppWebhookController extends Controller
{
    /** Meta's check when the webhook is saved: echo hub.challenge when the verify token matches. */
    public function verify(Request $request, Channels $channels, ?string $key = null): Response
    {
        $secrets = $channels->webhookSecrets($key);
        $token = (string) $request->query('hub_verify_token', '');
        if ($secrets === null || $request->query('hub_mode') !== 'subscribe' || ! hash_equals($secrets['verify'], $token)) {
            return response('Forbidden', 403);
        }

        return response((string) $request->query('hub_challenge', ''), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, Channels $channels, ?string $key = null): Response
    {
        $secrets = $channels->webhookSecrets($key);
        $body = $request->getContent();
        if ($secrets === null || ! Webhook::signatureValid($body, $request->header('X-Hub-Signature-256'), $secrets['secret'])) {
            return response('Forbidden', 403);
        }
        $payload = json_decode($body, true);
        if (is_array($payload)) {
            ProcessWhatsAppWebhook::dispatchAfterResponse($payload);
        }

        return response('OK', 200);
    }
}
