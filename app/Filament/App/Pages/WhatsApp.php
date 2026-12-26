<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\WhatsApp\WhatsAppSettingsActions;
use App\Domain\Exceptions\DomainException;
use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\GraphClient;
use App\Domain\WhatsApp\Phone;
use App\Domain\WhatsApp\Sender;
use App\Filament\App\Support\LimitedPage;
use App\Filament\App\Support\VoucherLinks;
use App\Filament\Support\Records;
use App\Filament\Support\Totals;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSetting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Validator;

/** Other → WhatsApp (module 33): which number sends, reminder and chat reply rules, and every message with its delivery status. */
class WhatsApp extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;
    use LimitedPage;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?string $navigationLabel = 'WhatsApp';

    protected static ?string $title = 'WhatsApp';

    protected static ?string $slug = 'whatsapp';

    protected string $view = 'filament.app.pages.whatsapp';

    public static function roleNeeds(): string
    {
        return 'company.use';
    }

    public function setting(): ?WhatsAppSetting
    {
        return WhatsAppSetting::query()->first();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $channels = app(Channels::class);
        $setting = $this->setting();
        $shared = $channels->shared();

        return [
            'setting' => $setting,
            'ready' => $channels->forCompany(Records::company()) !== null,
            'sharedPhone' => $shared?->displayPhone,
            'sharedReady' => $shared !== null,
            'webhookUrl' => $setting?->webhook_key ? route('api.whatsapp.webhook', ['key' => $setting->webhook_key]) : null,
            'testNumbers' => array_map(fn ($n): string => (string) Phone::local((string) Phone::wa((string) $n)), (array) config('whatsapp.allowed_numbers')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [$this->settingsAction(), $this->testAction()];
    }

    public function settingsAction(): Action
    {
        return Action::make('settings')->label(fn (): string => $this->setting() === null ? 'Set up WhatsApp' : 'Change settings')->icon(Heroicon::OutlinedCog6Tooth)
            ->modalHeading('WhatsApp settings')->modalSubmitActionLabel('Save')->modalWidth('2xl')
            ->fillForm(function (): array {
                $s = $this->setting();

                return [
                    'channel' => $s->channel ?? (app(Channels::class)->shared() !== null ? 'shared' : 'own'),
                    'phone_number_id' => $s?->phone_number_id, 'waba_id' => $s?->waba_id, 'display_phone' => $s?->display_phone,
                    'reminders_auto' => $s->reminders_auto ?? false, 'remind_before_days' => $s->remind_before_days ?? ($s === null ? 3 : null),
                    'remind_on_due' => $s->remind_on_due ?? true, 'remind_after_days' => $s->remind_after_days ?? ($s === null ? 7 : null),
                    'bot_enabled' => $s->bot_enabled ?? false,
                ];
            })
            ->schema(fn (): array => [
                Section::make('Number')->schema([
                    Radio::make('channel')->label('Send from')->options(WhatsAppSetting::CHANNELS)->required()->live()
                        ->disableOptionWhen(fn (string $value): bool => $value === 'shared' && app(Channels::class)->shared() === null)
                        ->helperText(fn (): string => app(Channels::class)->shared() === null
                            ? 'Aristo\'s number is not set up on this server yet.'
                            : 'With Aristo\'s number, customers see the Aristo name; your business name is in every message.'),
                    TextInput::make('phone_number_id')->label('Phone number ID')->maxLength(30)->visible(fn (Get $get): bool => $get('channel') === 'own')
                        ->helperText('Meta for Developers → your app → WhatsApp → API Setup.'),
                    TextInput::make('waba_id')->label('WhatsApp Business Account ID')->maxLength(30)->visible(fn (Get $get): bool => $get('channel') === 'own'),
                    TextInput::make('display_phone')->label('Phone number shown to customers')->maxLength(30)->visible(fn (Get $get): bool => $get('channel') === 'own'),
                    TextInput::make('access_token')->label('Permanent access token')->password()->revealable()->maxLength(1000)->autocomplete('new-password')
                        ->visible(fn (Get $get): bool => $get('channel') === 'own')
                        ->helperText(fn (): string => $this->setting()?->access_token ? 'Saved. Leave empty to keep it.' : 'From a System User with the whatsapp_business_messaging permission. Stored encrypted.'),
                    TextInput::make('app_secret')->label('App secret')->password()->revealable()->maxLength(200)->autocomplete('new-password')
                        ->visible(fn (Get $get): bool => $get('channel') === 'own')
                        ->helperText(fn (): string => $this->setting()?->app_secret ? 'Saved. Leave empty to keep it.' : 'Meta for Developers → your app → App settings → Basic.'),
                ]),
                Section::make('Payment reminders')->columns(3)->schema([
                    Toggle::make('reminders_auto')->label('Send reminders by themselves every day')->columnSpanFull()
                        ->helperText('Only for unpaid bills with a due date, to customers who agreed to WhatsApp messages. You can always send one by hand from a sales invoice.'),
                    TextInput::make('remind_before_days')->label('Days before the due date')->integer()->minValue(1)->maxValue(60)->placeholder('Off'),
                    Toggle::make('remind_on_due')->label('On the due date')->inline(false),
                    TextInput::make('remind_after_days')->label('Days after the due date')->integer()->minValue(1)->maxValue(90)->placeholder('Off'),
                ]),
                Section::make('Chat replies')->schema([
                    Toggle::make('bot_enabled')->label('Answer customers who write BILL, BALANCE or LEDGER')
                        ->helperText('The customer is found by the mobile number saved on the client. These replies are free for 24 hours after the customer writes.'),
                ]),
            ])
            ->action(function (array $data, WhatsAppSettingsActions $actions): void {
                $data = Validator::make($data, WhatsAppSettingsActions::rules())->validate();
                try {
                    $actions->save($data, Records::as(auth()->user(), User::class));
                } catch (DomainException $e) {
                    Notification::make()->danger()->title('Not saved')->body($e->getMessage())->persistent()->send();

                    return;
                }
                Notification::make()->success()->title('WhatsApp settings saved')->send();
            });
    }

    /** Meta's own hello_world template, which every WhatsApp account has: checks the number works. */
    public function testAction(): Action
    {
        return Action::make('test')->label('Send a test message')->icon(Heroicon::OutlinedPaperAirplane)->color('gray')
            ->visible(fn (): bool => app(Channels::class)->forCompany(Records::company()) !== null)
            ->modalHeading('Send a test message')->modalSubmitActionLabel('Send')
            ->modalDescription('Sends Meta\'s "hello_world" message. On Meta\'s test number it reaches only the numbers you added in Meta as test recipients.')
            ->schema(fn (): array => [TextInput::make('mobile')->label('Mobile number')->tel()->required()->regex('/^(\+?91)?[6-9]\d{9}$/')->placeholder('9876543210')])
            ->action(function (array $data): void {
                $company = Records::company();
                $channel = app(Channels::class)->forCompany($company);
                $to = Phone::wa((string) $data['mobile']);
                if ($channel === null || $to === null) {
                    return;
                }
                $row = app(Sender::class)->send($company, $to, 'test', fn (string $to): string => app(GraphClient::class)->template($channel, $to, 'hello_world', 'en_US', []), [
                    'user_id' => auth()->id(), 'template' => 'hello_world', 'body' => 'Test message',
                ]);
                $row->status === 'sent'
                    ? Notification::make()->success()->title('Test message sent')->body('Its delivery shows in the list below.')->send()
                    : Notification::make()->danger()->title('Test message not sent')->body((string) $row->error)->persistent()->send();
            });
    }

    public function table(Table $table): Table
    {
        return $table->heading('Messages')->modelLabel('message')->pluralModelLabel('messages')
            ->query(fn () => WhatsAppMessage::query()->with(['ledger', 'voucher', 'user']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Time')->dateTime('d-m-Y h:i A')->sortable()->summarize(Totals::count('Messages')),
                TextColumn::make('direction')->label('Way')->formatStateUsing(fn (string $state): string => $state === 'in' ? 'From customer' : 'To customer'),
                TextColumn::make('kind')->label('What')->formatStateUsing(fn (string $state): string => WhatsAppMessage::KINDS[$state] ?? $state),
                TextColumn::make('ledger.name')->label('Customer')->placeholder('—')->searchable(),
                TextColumn::make('phone')->label('Mobile')->formatStateUsing(fn (string $state): string => (string) (Phone::local($state) ?? $state)),
                TextColumn::make('voucher.voucher_number')->label('Bill')->placeholder('—')
                    ->url(fn (WhatsAppMessage $r): ?string => $r->voucher !== null ? VoucherLinks::edit($r->voucher) : null),
                TextColumn::make('body')->label('Message')->limit(60)->tooltip(fn (WhatsAppMessage $r): ?string => $r->body)->toggleable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => WhatsAppMessage::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'read', 'delivered' => 'success', 'failed' => 'danger', 'skipped' => 'warning', default => 'gray',
                    })->tooltip(fn (WhatsAppMessage $r): ?string => $r->error),
                TextColumn::make('user.name')->label('Sent by')->placeholder('Automatic')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(WhatsAppMessage::STATUSES),
                SelectFilter::make('kind')->label('What')->options(WhatsAppMessage::KINDS),
            ]);
    }
}
