<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Exceptions\DomainException;
use App\Filament\Support\Records;
use App\Models\EwayBill;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use UnitEnum;

/** Shared parts of the e-way bill and e-invoice pages (module 28): a table with actions under Billing. */
abstract class PortalTablePage extends Page implements HasActions, HasTable
{
    use InteractsWithActions;
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected string $view = 'filament.app.pages.portal-table';

    protected static function user(): User
    {
        return Records::as(auth()->user(), User::class);
    }

    /** Runs a change and tells its result; on a refusal an open form stays open. */
    protected function attempt(Closure $change, ?string $done = null, ?Action $action = null): mixed
    {
        try {
            $result = $change();
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            $action?->halt();

            return null;
        }
        if ($done !== null) {
            Notification::make()->success()->title($done)->send();
        }

        return $result;
    }

    /**
     * Date, number, party and amount of the bill; $prefix is "voucher." when the row is not the bill itself.
     *
     * @return array<string, TextColumn>
     */
    protected static function billColumns(string $prefix = ''): array
    {
        $bill = fn (mixed $r): Voucher => $r instanceof Voucher ? $r : $r->voucher;

        return [
            'date' => TextColumn::make($prefix.'date')->label('Bill date')->date('d-m-Y')->sortable($prefix === ''),
            'number' => TextColumn::make($prefix.'voucher_number')->label('Bill no.')->searchable()
                ->description(fn ($record): string => $bill($record)->voucher_type->label())->url(fn ($record): ?string => VoucherLinks::edit($bill($record))),
            'party' => TextColumn::make($prefix.'billing_name')->label('Party')->searchable()->wrap()
                ->state(fn ($record): string => $bill($record)->billing_name ?? $bill($record)->party->name ?? 'Cash'),
            'amount' => TextColumn::make($prefix.'grand_total')->label('Amount')->alignEnd()->weight('bold')->formatStateUsing(fn ($state): string => Money::format((string) $state)),
        ];
    }

    /** Cancel form of both portals. */
    protected function cancelAction(string $what, Closure $cancel): Action
    {
        return Action::make('cancelOnPortal')->label('Cancel')->icon('heroicon-o-x-circle')->color('danger')
            ->modalHeading("Cancel {$what}")->modalSubmitActionLabel('Mark as cancelled')->modalCancelActionLabel('Close')
            ->modalDescription('Cancel it on the government portal first; that is possible for 24 hours after it was made. Then note it here.')
            ->schema(fn (): array => [
                Select::make('reason')->label('Reason')->required()->options(EwayBill::CANCEL_REASONS)->default(2),
                TextInput::make('note')->label('Remarks')->maxLength(100),
                DateTimePicker::make('cancelled_at')->label('Cancelled on')->required()->seconds(false)->default(fn () => now()),
            ])
            ->action(fn ($record, array $data, Action $action) => $this->attempt(fn () => $cancel($record, (int) $data['reason'], $data['note'] ?? null, (string) $data['cancelled_at']), ucfirst($what).' cancelled', $action));
    }
}
