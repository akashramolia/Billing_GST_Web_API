<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Models\Ledger;
use App\Models\State;
use App\Pdf\InvoiceDesigns;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;

final class CompanyFields
{
    /** @return array<int, mixed> */
    public static function details(bool $creating): array
    {
        return [
            Section::make()->columnSpanFull()->columns(2)->schema([
                TextInput::make('name')->label('Company name')->required()->maxLength(150)->columnSpanFull(),
                Select::make('gst_registration_type')->label('GST registration')->options(['regular' => 'Regular (GST registered)', 'unregistered' => 'Unregistered'])
                    ->default('regular')->required()->live(),
                GstinPan::field(TextInput::make('gstin')->label('GSTIN')->length(15)->extraInputAttributes(['style' => 'text-transform:uppercase']))
                    ->required(fn ($get) => $get('gst_registration_type') === 'regular')
                    ->validationMessages(['required' => 'Enter the GSTIN, or set GST registration to Unregistered.'])
                    ->visible(fn ($get) => $get('gst_registration_type') !== 'unregistered'),
                TextInput::make('pan')->label('PAN')->length(10),
                Select::make('state_id')->label('State')->options(fn () => self::states())->searchable()->required(),
                Textarea::make('address')->rows(2)->maxLength(500)->columnSpanFull(),
                TextInput::make('city')->maxLength(100),
                TextInput::make('pincode')->numeric()->length(6),
                TextInput::make('mobile')->tel()->regex('/^[6-9]\d{9}$/'),
                TextInput::make('email')->email(),
                DateInput::make('books_begin_date')->label('Books begin from')
                    ->default(now()->month >= 4 ? now()->year.'-04-01' : (now()->year - 1).'-04-01')
                    ->helperText('Usually 1 April of the current financial year. Cannot be changed later.')
                    ->visible($creating),
            ]),
        ];
    }

    /** @return array<int, mixed> */
    public static function settings(): array
    {
        return [
            Section::make('Invoice')->columnSpanFull()->columns(2)->schema([
                Select::make('settings.invoice_template')->label('Default invoice design')
                    ->options(InvoiceDesigns::options())->required(),
                CheckboxList::make('settings.invoice_copies')->label('Copies to print')
                    ->options(['original' => 'Original', 'duplicate' => 'Duplicate', 'triplicate' => 'Triplicate'])->columns(3),
                Toggle::make('settings.show_discount_column')->label('Show discount column'),
                Toggle::make('settings.show_hsn')->label('Show HSN summary on invoice'),
                Select::make('settings.default_sales_ledger_id')->label('Default sales ledger')->placeholder('Sales Account')
                    ->options(fn () => Ledger::query()->whereNull('party_type')->orderBy('name')->pluck('name', 'id'))->searchable(),
                Select::make('settings.default_purchase_ledger_id')->label('Default purchase ledger')->placeholder('Purchase Account')
                    ->options(fn () => Ledger::query()->whereNull('party_type')->orderBy('name')->pluck('name', 'id'))->searchable(),
                Toggle::make('settings.round_off')->label('Round off invoice total to rupee'),
                Textarea::make('settings.invoice_terms')->label('Terms & conditions')->rows(3)->columnSpanFull(),
                Textarea::make('settings.bank_details')->label('Bank details on invoice')->rows(3),
                Grid::make(1)->schema([
                    FileUpload::make('qr_upload')->label('Payment QR code image (printed on invoices)')->image()->disk('local')
                        ->directory('tmp-uploads')->maxSize((int) config('billing.logo_max_kb'))->dehydrated(true)
                        ->helperText(fn ($record) => $record?->invoice_qr_path ? 'A QR code is saved. Upload a new image to replace it.' : 'PNG/JPG of your UPI QR from the bank app. Each bill prints it with the bill total filled in.'),
                    Toggle::make('remove_qr')->label('Remove saved QR code')->dehydrated(true)
                        ->visible(fn ($record) => (bool) $record?->invoice_qr_path),
                    TextInput::make('settings.upi_id')->label('UPI ID')->maxLength(100)
                        ->helperText('Used for the payment QR on bills when no QR image is uploaded.'),
                    TextInput::make('settings.signatory')->label('Authorised signatory name')->maxLength(100),
                ]),
            ]),
            Section::make('Stock & tax')->columnSpanFull()->columns(2)->schema([
                Toggle::make('settings.allow_negative_stock')->label('Allow negative stock')->helperText('Off: a sale cannot take stock below zero.'),
                Toggle::make('settings.rates_include_tax')->label('Rates include GST by default'),
            ]),
            Section::make('WhatsApp')->schema([
                Textarea::make('settings.whatsapp_message')->label('Share message')->rows(2)
                    ->helperText('Placeholders: {party} {type} {number} {date} {total} {link}'),
            ]),
        ];
    }

    /** @return array<int, string> */
    public static function states(): array
    {
        return State::query()->orderBy('name')->get()->mapWithKeys(fn (State $s) => [$s->id => $s->gst_code.' - '.$s->name])->all();
    }
}
