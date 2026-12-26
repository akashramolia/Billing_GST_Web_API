<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Models\AccountGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

/** Ledger / client / supplier form (modules 05, 06). */
final class LedgerForm
{
    /** @return array<int, mixed> */
    public static function components(bool $party): array
    {
        return [
            Section::make()->columnSpanFull()->columns(3)->schema([
                TextInput::make('name')->label($party ? 'Firm name' : 'Ledger name')->required()->maxLength(150)->columnSpan(2),
                TextInput::make('code')->maxLength(40),
                Select::make('group_id')->label('Group')->required(! $party)->visible(! $party)
                    ->options(fn () => AccountGroup::query()->orderBy('name')->pluck('name', 'id'))->searchable(),
                TextInput::make('opening_balance')->numeric()->minValue(0)->default('0')->prefix('₹'),
                Select::make('opening_type')->label('Dr / Cr')->options(['dr' => 'Dr', 'cr' => 'Cr'])->default($party ? null : 'dr'),
            ]),
            Section::make('GST & contact')->columnSpanFull()->columns(3)->schema([
                GstinPan::field(TextInput::make('gstin')->label('GSTIN')->length(15)->extraInputAttributes(['style' => 'text-transform:uppercase'])),
                TextInput::make('pan')->label('PAN')->length(10),
                Select::make('state_id')->label('State')->options(fn () => CompanyFields::states())->searchable()->required($party),
                Textarea::make('address')->rows(2)->maxLength(500)->columnSpan(2),
                TextInput::make('city')->maxLength(100),
                TextInput::make('pincode')->numeric()->length(6),
                TextInput::make('mobile')->tel()->regex('/^[6-9]\d{9}$/'),
                TextInput::make('email')->email(),
                Toggle::make('whatsapp_opt_in')->label('Agreed to WhatsApp messages')->visible($party)->inline(false)
                    ->helperText('Tick only once the customer has agreed. Payment reminders on WhatsApp go only to customers who agreed.'),
            ]),
            Section::make('Credit & bank')->columnSpanFull()->columns(3)->collapsed(! $party)->schema([
                TextInput::make('credit_days')->numeric()->minValue(0)->maxValue(3650)->visible($party),
                TextInput::make('credit_limit')->numeric()->minValue(0)->prefix('₹')->visible($party),
                Toggle::make('maintain_bill_by_bill')->label('Bill-wise tracking')->default($party),
                TextInput::make('bank_name')->maxLength(100),
                TextInput::make('bank_account_no')->label('Account no.')->maxLength(40),
                TextInput::make('ifsc')->label('IFSC')->length(11),
                Toggle::make('is_active')->label('Active')->default(true),
            ]),
        ];
    }
}
