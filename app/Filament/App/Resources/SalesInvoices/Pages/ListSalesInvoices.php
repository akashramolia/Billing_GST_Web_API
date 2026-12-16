<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SalesInvoices\Pages;

use App\Actions\Export\TallySalesExportActions;
use App\Filament\App\Resources\SalesInvoices\SalesInvoiceResource;
use App\Filament\App\Support\WorkingYear;
use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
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
            Action::make('exportTally')->label('Export to Tally (XML)')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->modalDescription('Posted sales invoices in this period, as an XML file to import in Tally (Gateway of Tally → Import → Transactions). Ledgers, stock items and units the invoices use are included.')
                ->modalSubmitActionLabel('Download')
                ->schema([
                    DatePicker::make('from')->native(false)->displayFormat('d-m-Y')->required()
                        ->default(fn () => WorkingYear::get()->start_date ?? now()->startOfMonth()),
                    DatePicker::make('to')->native(false)->displayFormat('d-m-Y')->required()->afterOrEqual('from')
                        ->default(fn () => WorkingYear::get()->end_date ?? now()),
                    TextInput::make('voucher_type')->label('Tally voucher type')->default('Sales')->maxLength(50)
                        ->helperText('The sales voucher type name in your Tally company, for example Sales or Sales Online.'),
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
            CreateAction::make(),
        ];
    }
}
