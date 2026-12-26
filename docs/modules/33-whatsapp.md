# 33 — WhatsApp reminders and chat replies

T-282, asked by Akash on 26 Dec 2026 ("Start building it"). Uses Meta's WhatsApp Cloud API (Graph API), pure PHP over HTTPS, so it runs on Hostinger shared hosting.

## What it does

| Part | Where | Notes |
|---|---|---|
| **Settings** | Web: Other → WhatsApp → Set up WhatsApp | Aristo's shared number (from the server `.env`) or the business's own number (phone number ID, WABA ID, access token, app secret, stored encrypted per company in `whatsapp_settings`). Reminder rules and chat replies on/off. Owner or a role with `company.use`. |
| **Consent** | Client form: "Agreed to WhatsApp messages"; API `whatsapp_opt_in` on clients/ledgers | `ledgers.whatsapp_opt_in` + `whatsapp_opt_in_at`. Reminders go only to customers who agreed. A customer can also reply STOP / START. |
| **Reminder by hand** | Sales invoice → menu → "Send WhatsApp reminder"; API `POST /companies/{c}/sales-invoices/{id}/whatsapp-reminder` | Template message with the bill PDF as header, name, business, bill no., amount still due, due date, and a "Pay now" button. Refused (422 `WHATSAPP_REMINDER_REFUSED`) with the reason: not set up, no mobile, no consent, no bill-wise tracking, nothing due, cancelled. |
| **Automatic reminders** | Scheduler, daily at `WHATSAPP_REMINDER_TIME` (10:00) | Companies with "Send reminders by themselves" on. For unpaid sales bills **with a due date** (credit days), to customers who agreed: N days before, on the due date, N days after. Each one once per bill (`reminder_key` before-3 / due / after-7, unique per bill). Off by default. |
| **Pay page** | `/billing/pay/{token}` | Amount still due, "Pay with a UPI app" (`upi://pay` for that amount from the company's UPI ID), QR, link to the bill PDF. Same token table and rules as the share link (module 19): random, 30 days for WhatsApp, revocable, 410 once cancelled. |
| **Chat replies** | Webhook | A customer who writes gets free replies for 24 hours (Meta "service" messages, no template): **BILL** latest sales bill PDF, **BALANCE** amount due with up to 5 unpaid bills and their pay links, **LEDGER** statement PDF from the start of the financial year to today (company's ledger print style), **STOP / START** reminders off/on. Plain wording works too: the words count anywhere in the message ("please send my last bill", "how much is pending", "I want to pay", "baki", "hisab", "khata"); STOP, START, SWITCH and MENU only as the whole message. Anything else, "hi" too, gets a **menu to tap** (WhatsApp list: Latest bill, Amount due and pay, Account statement, Stop / Get reminders); a tapped row comes back with its id. Chat replies are on by default when a company sets WhatsApp up (Akash 26 Dec: "if any client say hi then whatsapp should auto respond"). The customer is found by the 10-digit mobile on the client (`party_type` customer, active). On the shared number a person who is a customer of several businesses picks one from a list (or types its number); SWITCH picks again. A number that is nobody's customer gets one short general reply on the shared number, nothing on an own number. |
| **Log** | Other → WhatsApp (table); API `GET /companies/{c}/whatsapp-messages` | Every message out and in, with Meta's status (sent → delivered → read, or failed with Meta's reason) from the webhook. Totals row = count. |
| **Test message** | Other → WhatsApp → Send a test message | Meta's `hello_world` template to a typed number, to check the number works. |

Not in v1: making a sales bill by chat (owner sends items, gets a preview, replies OK), Claude-written free-text answers, the mobile app screens (API is ready: reminder endpoint, log, `whatsapp_opt_in`), a "chat with us" QR on the printed bill.

## Safety while testing

- Nothing is sent until the server `.env` has a phone number ID and token (shared) or the company saves its own number, **and** the company saves its WhatsApp settings.
- `WHATSAPP_ALLOWED_NUMBERS=9876543210,9123456789`: only these numbers get messages; everything else is logged as "Not sent". The WhatsApp page shows a "Test mode" box while it is set. Meta's test number also reaches only the 5 numbers added in Meta.
- Automatic reminders and chat replies are off until a company turns them on.

## Code

`app/Domain/WhatsApp`: `GraphClient` (Graph API calls), `Channels` (which number, webhook secrets), `Sender` (sends + log + allowed numbers), `Reminders`, `Bot`, `Webhook`, `Documents` (bill and statement PDFs), `PayLinks`, `Phone`. Webhook: `Api\WhatsAppWebhookController`, handled after the 200 by `ProcessWhatsAppWebhook::dispatchAfterResponse` (no queue wait). Settings: `Actions\WhatsApp\WhatsAppSettingsActions`. Web: `Filament\App\Pages\WhatsApp`, reminder action in `VoucherResourceBase`. Tests: `tests/Feature/Domain/WhatsAppTest.php`.

Webhook security: GET verify needs the verify token; every POST must carry `X-Hub-Signature-256` = HMAC-SHA256 of the raw body with the app secret, else 403. Meta may post an event twice; each message id is handled once.

## Setup for Akash (Meta side)

1. **Meta app:** developers.facebook.com → Create app → type Business → add the **WhatsApp** product. Use the free test number to start.
2. **Test recipients:** WhatsApp → API Setup → add up to 5 numbers (yours) and confirm each with the code Meta sends.
3. **Permanent token:** business.facebook.com → Settings → System users → add one (Admin) → Add assets: the app and the WhatsApp account → Generate token with `whatsapp_business_messaging` and `whatsapp_business_management`. The API Setup page token expires in 24 hours.
4. **Server `.env`** (`~/billing_shared/.env`, never in Git or chat):

```
WHATSAPP_PHONE_NUMBER_ID=   # WhatsApp → API Setup → Phone number ID
WHATSAPP_WABA_ID=           # WhatsApp Business Account ID, same page
WHATSAPP_DISPLAY_PHONE=     # the number customers see, e.g. +91 98xxxxxx10
WHATSAPP_ACCESS_TOKEN=      # the System User token from step 3
WHATSAPP_APP_SECRET=        # App settings → Basic → App secret
WHATSAPP_VERIFY_TOKEN=      # any long random text you choose; type the same in step 5
WHATSAPP_ALLOWED_NUMBERS=   # your test numbers while testing, comma separated
```

   Then `php artisan config:clear` (the deploy script does `optimize`, which caches config).
5. **Webhook:** WhatsApp → Configuration → Edit → Callback URL `https://aristo.org.in/billing/api/v1/whatsapp/webhook`, Verify token = `WHATSAPP_VERIFY_TOKEN`. Then subscribe the **messages** field.
6. **Template:** WhatsApp Manager → Message templates → Create, as below. Wait for approval (minutes to a day).
7. **In Aristo:** company → Other → WhatsApp → Set up WhatsApp → "Aristo's WhatsApp number", turn on chat replies; tick "Agreed to WhatsApp messages" on a test client with your number; Send a test message; then "Send WhatsApp reminder" on one of that client's bills.
8. **Going live:** add your own number in WhatsApp Manager, a payment method, and business verification (GST certificate, aristo.org.in). Put the new phone number ID in `.env`, empty `WHATSAPP_ALLOWED_NUMBERS`.

A business that wants its **own** number makes its own Meta app the same way, enters phone number ID, WABA ID, token and app secret under "Our own WhatsApp number", and pastes the webhook URL and verify token shown on its WhatsApp page into its Meta app (URL ends in its own key). It needs the same template, under the same name, in its own WhatsApp account.

### Reminder template to submit

| Field | Value |
|---|---|
| Name | `bill_payment_reminder` (or set `WHATSAPP_REMINDER_TEMPLATE`) |
| Category | Utility |
| Language | English (`en`; set `WHATSAPP_TEMPLATE_LANGUAGE` if you pick English (US) `en_US`) |
| Header | Document (sample: any bill PDF) |
| Body | `Hello {{1}}, this is a payment reminder from {{2}} for bill {{3}}. Amount due: ₹{{4}}. Due date: {{5}}. The bill is attached. Reply BALANCE to see your balance or LEDGER for your account statement.` |
| Body samples | {{1}} Radhe Pump Industries · {{2}} ABC Traders · {{3}} INV/26-27/0042 · {{4}} 1,180.00 · {{5}} 16-12-2026 |
| Footer | `Sent with Aristo: Billing & GST` |
| Button | Visit website · text `Pay now` · Dynamic URL `https://aristo.org.in/billing/pay/{{1}}` · sample `AbCdEf0123456789AbCdEf0123456789AbCdEf0123456789` |

The code sends exactly these parameters in this order. Without the button, set `WHATSAPP_REMINDER_PAY_BUTTON=false`.

## Costs

Meta charges for each reminder, because the business starts the chat with a template. Replies inside the 24 hours after a customer writes are free service messages. WhatsApp Manager shows the current prices for India. So reminders go out only when a business turns them on, and customers can ask for bills and balances by chat.
