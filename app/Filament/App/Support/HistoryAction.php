<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Accounting\AuditTrail;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

/** "History" menu button (T-140): who created, edited, cancelled or deleted the record, with old → new values. */
final class HistoryAction
{
    public static function make(): Action
    {
        return Action::make('history')->label('History')->icon('heroicon-o-clock')
            ->modalHeading(fn (Model $record) => 'History · '.self::title($record))
            ->modalContent(fn (Model $record) => view('filament.app.audit-history', ['entries' => AuditTrail::present($record)]))
            ->modalWidth('2xl')
            ->modalSubmitAction(false)->modalCancelActionLabel('Close');
    }

    private static function title(Model $record): string
    {
        return (string) ($record->getAttribute('voucher_number') ?? $record->getAttribute('name') ?? '');
    }
}
