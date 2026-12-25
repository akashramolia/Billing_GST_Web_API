<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SalesInvoices\Pages;

use App\Actions\Export\TallySalesExportActions;
use App\Domain\Access\Access;
use App\Filament\App\Pages\ImportFlipkart;
use App\Filament\App\Pages\ImportMeesho;
use App\Filament\App\Pages\ImportSalesXml;
use App\Filament\App\Resources\SalesInvoices\SalesInvoiceResource;
use App\Filament\App\Support\DateInput;
use App\Filament\App\Support\WorkingYear;
use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListSalesInvoices extends ListRecords
{
    protected static string $resource = SalesInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportTally')->label('Export sales (XML)')->visible(fn (): bool => Access::can('backup.use'))->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->modalDescription('Posted sales invoices in this period, as an XML file to import in your accounting software (Import → Transactions). Ledgers, stock items and units the invoices use are included.')
                ->modalSubmitActionLabel('Download')
                ->schema([
                    DateInput::make('from')->required()
                        ->default(fn () => WorkingYear::get()->start_date ?? now()->startOfMonth()),
                    DateInput::make('to')->required()->afterOrEqual('from')
                        ->default(fn () => WorkingYear::get()->end_date ?? now()),
                    TextInput::make('voucher_type')->label('Voucher type')->default('Sales')->maxLength(50)
                        ->helperText('The sales voucher type in your accounting software, for example Sales or Sales Online.'),
                ])
                ->action(function (array $data, TallySalesExportActions $actions): ?StreamedResponse {
                    /** @var Company $company */
                    $company = Filament::getTenant();
                    /** @var User|null $user */
                    $user = Auth::user();
                    try {
                        return $actions->download($company, $user, $data);
                    } catch (ValidationException $e) {
                        Notification::make()->warning()->title(collect($e->errors())->flatten()->first() ?? 'Nothing to export')->send();

                        return null;
                    }
                }),
            Action::make('importXml')->label('Import sales (XML)')->visible(fn (): bool => ImportSalesXml::canAccess())->icon(Heroicon::OutlinedArrowUpTray)->color('gray')
                ->url(fn (): string => ImportSalesXml::getUrl(['only' => 'sales'])),
            ActionGroup::make([
                Action::make('importMeesho')->label('Meesho')->icon(Heroicon::OutlinedShoppingBag)->url(fn (): string => ImportMeesho::getUrl()),
                Action::make('importFlipkart')->label('Flipkart')->icon(Heroicon::OutlinedShoppingBag)->url(fn (): string => ImportFlipkart::getUrl()),
            ])->label('Import online sales')->visible(fn (): bool => ImportMeesho::canAccess())->icon(Heroicon::OutlinedShoppingBag)->color('gray')->button(),
            CreateAction::make(),
        ];
    }
}
