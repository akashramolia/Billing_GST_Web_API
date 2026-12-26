<?php

declare(strict_types=1);

use App\Domain\Exceptions\DomainException;
use App\Domain\WhatsApp\Bot;
use App\Domain\WhatsApp\Phone;
use App\Domain\WhatsApp\Reminders;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Filament\App\Pages\WhatsApp;
use App\Models\BillReference;
use App\Models\Ledger;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSetting;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/** T-282, module 33: WhatsApp payment reminders, chat replies (BILL, BALANCE, LEDGER, STOP), webhook and log. */
beforeEach(function () {
    config([
        'whatsapp.phone_number_id' => '1111', 'whatsapp.access_token' => 'shared-token', 'whatsapp.display_phone' => '+1 555 0100',
        'whatsapp.app_secret' => 'app-secret', 'whatsapp.verify_token' => 'verify-me', 'whatsapp.allowed_numbers' => [],
    ]);
    $this->sent = [];
    $counter = 0;
    $this->metaError = null;
    Http::fake(function (HttpRequest $request) use (&$counter) {
        $counter++;
        if ($this->metaError !== null) {
            return Http::response(['error' => $this->metaError], 400);
        }
        $this->sent[] = $request;

        return str_ends_with($request->url(), '/media')
            ? Http::response(['id' => 'media-'.$counter])
            : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.'.$counter]]]);
    });

    $this->user = $this->makeUser();
    $this->company = $this->makeCompany($this->user);
    WhatsAppSetting::query()->create(['channel' => 'shared', 'bot_enabled' => true, 'reminders_auto' => true, 'remind_before_days' => 3, 'remind_on_due' => true, 'remind_after_days' => 7]);
    $this->client = $this->party('Radhe Pump Industries');
    $this->client->update(['mobile' => '9876543210', 'whatsapp_opt_in' => true]);
    $this->product = $this->product('Bolt', '18', '1000', '100');
    $this->bill = $this->voucher(VoucherType::Sales, ['date' => '2026-12-01', 'party_ledger_id' => $this->client->id, 'credit_days' => 15,
        'items' => [['product_id' => $this->product->id, 'qty' => '10', 'rate' => '100']]], $this->user);
});

/** Messages posted to Meta's /messages endpoint, as arrays. @return list<array<string, mixed>> */
function metaMessages(array $sent): array
{
    return array_values(array_map(fn (HttpRequest $r): array => $r->data(), array_filter($sent, fn (HttpRequest $r): bool => str_ends_with($r->url(), '/messages'))));
}

/** A webhook post from Meta, signed with the app secret. */
function postWebhook(object $test, array $payload, ?string $secret = 'app-secret')
{
    $body = (string) json_encode($payload);
    $headers = ['CONTENT_TYPE' => 'application/json'];
    if ($secret !== null) {
        $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    return $test->call('POST', '/api/v1/whatsapp/webhook', [], [], [], $headers, $body);
}

function inbound(string $from, string $text, string $id = 'wamid.in1'): array
{
    return ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]];
}

/** The customer tapped a row of a list the bot sent. */
function tapped(string $from, string $rowId, string $id): array
{
    $payload = inbound($from, '', $id);
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = ['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'interactive',
        'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => $rowId, 'title' => 'whatever the row said']]];

    return $payload;
}

it('answers Meta\'s webhook check only with the verify token', function () {
    $this->get('/api/v1/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=4711')->assertOk()->assertSeeText('4711');
    $this->get('/api/v1/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=4711')->assertForbidden();
});

it('refuses webhook posts without Meta\'s signature', function () {
    postWebhook($this, inbound('919876543210', 'balance'), null)->assertForbidden();
    postWebhook($this, inbound('919876543210', 'balance'), 'another-secret')->assertForbidden();
    expect($this->sent)->toBe([]);
});

it('replies to BALANCE with the amount due and a pay link for each unpaid bill', function () {
    postWebhook($this, inbound('919876543210', 'Balance?'))->assertOk();

    $messages = metaMessages($this->sent);
    expect($messages)->toHaveCount(1)->and($messages[0]['to'])->toBe('919876543210')->and($messages[0]['type'])->toBe('text');
    $text = $messages[0]['text']['body'];
    expect($text)->toContain('Your balance with ABC Traders is ₹ 1,180.00 to pay.')
        ->toContain($this->bill->voucher_number.' of 01-12-2026: ₹ 1,180.00, due 16-12-2026')
        ->toContain('/pay/');

    $log = WhatsAppMessage::query()->orderBy('id')->get();
    expect($log->pluck('direction')->all())->toBe(['in', 'out'])
        ->and($log[0]->body)->toBe('Balance?')->and($log[1]->kind)->toBe('balance')->and($log[1]->ledger_id)->toBe($this->client->id);

    // The same event posted again by Meta is answered once.
    postWebhook($this, inbound('919876543210', 'Balance?'))->assertOk();
    expect(metaMessages($this->sent))->toHaveCount(1);
});

it('sends the latest bill as a PDF for BILL and the statement for LEDGER', function () {
    postWebhook($this, inbound('919876543210', 'bill', 'wamid.a'))->assertOk();
    postWebhook($this, inbound('919876543210', 'LEDGER', 'wamid.b'))->assertOk();

    $uploads = array_values(array_filter($this->sent, fn (HttpRequest $r): bool => str_ends_with($r->url(), '/media')));
    expect($uploads)->toHaveCount(2)->and($uploads[0]->hasHeader('Authorization', 'Bearer shared-token'))->toBeTrue();
    $messages = metaMessages($this->sent);
    expect($messages[0]['type'])->toBe('document')->and($messages[0]['document']['caption'])->toContain('Bill '.$this->bill->voucher_number)
        ->and($messages[1]['type'])->toBe('document')->and($messages[1]['document']['filename'])->toBe('Statement-Radhe-Pump-Industries.pdf');
    expect(WhatsAppMessage::query()->where('direction', 'out')->pluck('kind')->all())->toBe(['bill', 'ledger']);
});

it('answers "hi" with a menu to tap, and a tapped row does what it says', function () {
    postWebhook($this, inbound('919876543210', 'Hi', 'wamid.h'))->assertOk();
    $menu = metaMessages($this->sent)[0];
    expect($menu['type'])->toBe('interactive')->and($menu['interactive']['type'])->toBe('list')
        ->and($menu['interactive']['body']['text'])->toContain('Hello Radhe Pump Industries! This is ABC Traders on WhatsApp')
        ->and(array_column($menu['interactive']['action']['sections'][0]['rows'], 'id'))->toBe(['BILL', 'BALANCE', 'LEDGER', 'STOP']);
    foreach ($menu['interactive']['action']['sections'][0]['rows'] as $row) {
        expect(mb_strlen($row['title']))->toBeLessThanOrEqual(24)->and(mb_strlen($row['description']))->toBeLessThanOrEqual(72);
    }

    postWebhook($this, tapped('919876543210', 'BALANCE', 'wamid.t1'))->assertOk();
    expect(metaMessages($this->sent)[1]['text']['body'])->toContain('Your balance with ABC Traders is ₹ 1,180.00 to pay.');
});

it('understands plain wording', function () {
    expect(Bot::intent('Please send my last bill'))->toBe('bill')
        ->and(Bot::intent('how much is left?'))->toBe('balance')
        ->and(Bot::intent('kitna baaki hai'))->toBe('balance')
        ->and(Bot::intent('I want to pay'))->toBe('balance')
        ->and(Bot::intent('hisab bhejo'))->toBe('ledger')
        ->and(Bot::intent('Account statement please'))->toBe('ledger')
        ->and(Bot::intent('stop'))->toBe('stop')
        ->and(Bot::intent("don't stop the bills"))->toBe('bill')
        ->and(Bot::intent('please do not stop'))->toBeNull()
        ->and(Bot::intent('hello'))->toBeNull();
});

it('turns reminders off with STOP and on with START', function () {
    postWebhook($this, inbound('919876543210', 'STOP', 'wamid.s'))->assertOk();
    expect($this->client->fresh()->whatsapp_opt_in)->toBeFalse()->and($this->client->fresh()->whatsapp_opt_in_at)->toBeNull();
    postWebhook($this, inbound('919876543210', 'start', 'wamid.t'))->assertOk();
    expect($this->client->fresh()->whatsapp_opt_in)->toBeTrue()->and($this->client->fresh()->whatsapp_opt_in_at)->not->toBeNull();
});

it('gives a number that is no customer a short general reply and keeps nothing', function () {
    postWebhook($this, inbound('919999999999', 'hi'))->assertOk();
    $messages = metaMessages($this->sent);
    expect($messages)->toHaveCount(1)->and($messages[0]['text']['body'])->toBe(config('whatsapp.unknown_reply'))
        ->and(WhatsAppMessage::query()->withoutGlobalScope('company')->count())->toBe(0);
});

it('asks which business when the number is a customer of two on the shared number', function () {
    $other = app(CurrentCompany::class)->runAs($this->makeCompany($this->user, '24', ['name' => 'XYZ Stores']), function () {
        WhatsAppSetting::query()->create(['channel' => 'shared', 'bot_enabled' => true]);
        $p = $this->party('Radhe at XYZ');
        $p->update(['mobile' => '9876543210']);

        return app(CurrentCompany::class)->require();
    });
    app(CurrentCompany::class)->set($this->company);

    postWebhook($this, inbound('919876543210', 'balance', 'wamid.1'))->assertOk();
    $rows = metaMessages($this->sent)[0]['interactive']['action']['sections'][0]['rows'];
    expect(array_column($rows, 'title'))->toBe(['ABC Traders', 'XYZ Stores'])->and(array_column($rows, 'id'))->toBe(['1', '2']);

    postWebhook($this, tapped('919876543210', '2', 'wamid.2'))->assertOk();
    expect(metaMessages($this->sent)[1]['interactive']['body']['text'])->toContain('This is XYZ Stores on WhatsApp');
    postWebhook($this, inbound('919876543210', 'balance', 'wamid.3'))->assertOk();
    expect(metaMessages($this->sent)[2]['text']['body'])->toBe('Nothing is due to XYZ Stores. Thank you!');
    expect(app(CurrentCompany::class)->runAs($other, fn () => WhatsAppMessage::query()->where('direction', 'in')->count()))->toBe(2);
});

it('keeps delivery statuses in order and records why a message failed', function () {
    $row = app(Reminders::class)->send($this->company, $this->bill, $this->user);
    $status = fn (string $s, array $extra = []) => ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => [
        'metadata' => ['phone_number_id' => '1111'], 'statuses' => [['id' => $row->wa_message_id, 'status' => $s, 'timestamp' => (string) time()] + $extra],
    ]]]]]];

    postWebhook($this, $status('read'))->assertOk();
    postWebhook($this, $status('delivered'))->assertOk();
    expect($row->fresh()->status)->toBe('read')->and($row->fresh()->read_at)->not->toBeNull()->and($row->fresh()->delivered_at)->not->toBeNull();

    postWebhook($this, $status('failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]))->assertOk();
    expect($row->fresh()->status)->toBe('failed')->and($row->fresh()->error)->toStartWith('Message undeliverable');
});

it('sends a reminder as the template with the bill PDF, the amounts and a pay button', function () {
    $row = app(Reminders::class)->send($this->company, $this->bill, $this->user);
    expect($row->status)->toBe('sent')->and($row->user_id)->toBe($this->user->id);

    $message = metaMessages($this->sent)[0];
    expect($message['type'])->toBe('template')->and($message['template']['name'])->toBe('bill_payment_reminder')->and($message['template']['language']['code'])->toBe('en');
    [$header, $body, $button] = $message['template']['components'];
    expect($header['parameters'][0]['type'])->toBe('document')
        ->and(array_column($body['parameters'], 'text'))->toBe(['Radhe Pump Industries', 'ABC Traders', $this->bill->voucher_number, '1,180.00', '16-12-2026'])
        ->and($button['sub_type'])->toBe('url');

    // The button opens the pay page: amount due, UPI button for that amount, the bill PDF.
    $this->company->update(['settings' => array_merge($this->company->settings ?? [], ['upi_id' => 'shop@okhdfcbank'])]);
    $token = $button['parameters'][0]['text'];
    $page = $this->get('/pay/'.$token)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $page->assertSeeText('ABC Traders')->assertSeeText('₹ 1,180.00')->assertSee('upi://pay?pa=shop@okhdfcbank', false)->assertSee('/s/'.$token, false);
});

it('refuses a reminder without consent, a mobile number or anything due', function () {
    $this->client->update(['whatsapp_opt_in' => false]);
    expect(app(Reminders::class)->refusal($this->company, $this->bill))->toContain('has not agreed');
    $this->client->update(['whatsapp_opt_in' => true, 'mobile' => null]);
    expect(app(Reminders::class)->refusal($this->company, $this->bill->fresh()))->toContain('has no mobile number');
    $this->client->update(['mobile' => '9876543210']);

    $bill = BillReference::query()->where('voucher_id', $this->bill->id)->firstOrFail();
    $this->voucher(VoucherType::Receipt, ['date' => '2026-12-05', 'cash_bank_ledger_id' => Ledger::system(SystemLedger::Cash)->id, 'payment_mode' => 'cash',
        'items' => [['ledger_id' => $this->client->id, 'amount' => '1180', 'allocations' => [['type' => 'against', 'bill_reference_id' => $bill->id, 'amount' => '1180']]]]], $this->user);
    expect(app(Reminders::class)->refusal($this->company, $this->bill->fresh()))->toBe('Nothing is due on this bill.');
    expect(fn () => app(Reminders::class)->send($this->company, $this->bill->fresh()))->toThrow(DomainException::class);
    expect($this->sent)->toBe([]);
});

it('sends the day\'s automatic reminders once: before, on and after the due date', function () {
    $reminders = app(Reminders::class);
    expect($reminders->runDue(CarbonImmutable::parse('2026-12-12')))->toBe(['sent' => 0, 'failed' => 0, 'skipped' => 0]);
    expect($reminders->runDue(CarbonImmutable::parse('2026-12-13')))->toBe(['sent' => 1, 'failed' => 0, 'skipped' => 0]);
    expect($reminders->runDue(CarbonImmutable::parse('2026-12-13')))->toBe(['sent' => 0, 'failed' => 0, 'skipped' => 0]);
    expect($reminders->runDue(CarbonImmutable::parse('2026-12-16'))['sent'])->toBe(1);
    expect($reminders->runDue(CarbonImmutable::parse('2026-12-23'))['sent'])->toBe(1);
    expect(WhatsAppMessage::query()->pluck('reminder_key')->all())->toBe(['before-3', 'due', 'after-7']);

    // Switched off: nothing.
    WhatsAppSetting::query()->update(['reminders_auto' => false]);
    WhatsAppMessage::query()->delete();
    expect($reminders->runDue(CarbonImmutable::parse('2026-12-16'))['sent'])->toBe(0);
});

it('sends only to the test numbers while WHATSAPP_ALLOWED_NUMBERS is set', function () {
    config(['whatsapp.allowed_numbers' => ['9000000001']]);
    $row = app(Reminders::class)->send($this->company, $this->bill, $this->user);
    expect($row->status)->toBe('skipped')->and($this->sent)->toBe([]);

    config(['whatsapp.allowed_numbers' => ['+91 98765 43210']]);
    expect(app(Reminders::class)->send($this->company, $this->bill, $this->user)->status)->toBe('sent');
});

it('logs a refusal from Meta as failed with its reason', function () {
    $this->metaError = ['message' => 'Template name does not exist in the translation', 'code' => 132001];
    $row = app(Reminders::class)->send($this->company, $this->bill, $this->user);
    expect($row->status)->toBe('failed')->and($row->error)->toContain('Template name does not exist')->toContain('132001');
});

it('sends a reminder through the API and lists the log, for this company only', function () {
    Sanctum::actingAs($this->user);
    $this->postJson("/api/v1/companies/{$this->company->id}/sales-invoices/{$this->bill->id}/whatsapp-reminder")
        ->assertCreated()->assertJsonPath('data.kind', 'reminder')->assertJsonPath('data.status', 'sent');
    $this->getJson("/api/v1/companies/{$this->company->id}/whatsapp-messages")
        ->assertOk()->assertJsonPath('meta.totals.count', 1)->assertJsonPath('data.0.voucher.number', $this->bill->voucher_number);

    $this->client->update(['whatsapp_opt_in' => false]);
    $this->postJson("/api/v1/companies/{$this->company->id}/sales-invoices/{$this->bill->id}/whatsapp-reminder")
        ->assertStatus(422)->assertJsonPath('code', 'WHATSAPP_REMINDER_REFUSED');

    // Another subscriber sees neither the bill nor the log.
    $stranger = $this->makeUser();
    $theirs = $this->makeCompany($stranger);
    Sanctum::actingAs($stranger);
    $this->postJson("/api/v1/companies/{$theirs->id}/sales-invoices/{$this->bill->id}/whatsapp-reminder")->assertNotFound();
    $this->getJson("/api/v1/companies/{$theirs->id}/whatsapp-messages")->assertOk()->assertJsonPath('meta.totals.count', 0);
    $this->getJson("/api/v1/companies/{$this->company->id}/whatsapp-messages")->assertNotFound();
});

it('keeps the opt-in on the client through the API', function () {
    Sanctum::actingAs($this->user);
    $this->putJson("/api/v1/companies/{$this->company->id}/clients/{$this->client->id}", ['name' => 'Radhe Pump Industries', 'state_id' => $this->client->state_id, 'whatsapp_opt_in' => false])
        ->assertOk()->assertJsonPath('data.whatsapp_opt_in', false)->assertJsonPath('data.whatsapp_opt_in_at', null);
});

it('shows the WhatsApp page with its settings and messages', function () {
    app(Reminders::class)->send($this->company, $this->bill, $this->user);
    $this->actingAs($this->user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->company);
    $this->get(WhatsApp::getUrl())->assertOk()->assertSeeText('Aristo\'s WhatsApp number')->assertSeeText('Bill reminder')->assertSeeText('Ready');
});

it('reads Indian mobile numbers in every usual form', function () {
    expect(Phone::wa('98765 43210'))->toBe('919876543210')->and(Phone::wa('+91-9876543210'))->toBe('919876543210')
        ->and(Phone::wa('09876543210'))->toBe('919876543210')->and(Phone::wa('12345'))->toBeNull()
        ->and(Phone::local('919876543210'))->toBe('9876543210')->and(Bot::word(' balance? please'))->toBe('BALANCE');
});
