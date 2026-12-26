<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Access\Access;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Returns\GstStatementFile;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Filament\Support\Records;
use App\Models\GstStatement;
use App\Models\User;
use App\Support\TmpUpload;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/** GST utility: GSTR-1, IFF, GSTR-3B, GSTR-2A / 2B matching (module 27), ITC and output registers, rate-wise totals. */
class GstReports extends Reports
{
    protected static ?string $section = 'gst';

    protected static ?string $slug = 'reports/gst';

    /** "2a" or "2b" when that report is open. */
    public function statementKind(): ?string
    {
        return match ($this->reportKey()) {
            'gstr-2a' => '2a', 'gstr-2b' => '2b', default => null,
        };
    }

    public function uploadStatementAction(): Action
    {
        return Action::make('uploadStatement')->visible(fn (): bool => Access::can('gst_reports.edit'))->outlined()->icon(Heroicon::OutlinedArrowUpTray)
            ->label(fn (): string => 'Upload '.(GstStatement::KINDS[$this->statementKind() ?? '2b']).' file')
            ->modalSubmitActionLabel('Upload')
            ->modalDescription('On the GST portal open the return month, choose Download, then "Generate JSON file to download". Upload that file here. A new file for the same month replaces the earlier one.')
            ->schema(fn (): array => [
                FileUpload::make('file')->label('JSON file')->required()->disk('local')->directory('tmp-uploads')->storeFileNamesIn('file_name')
                    ->acceptedFileTypes(['application/json', 'text/plain', 'application/octet-stream', '.json'])
                    ->maxSize((int) config('billing.import_max_kb')),
            ])
            ->action(function (array $data, GstStatementFile $files): void {
                $path = TmpUpload::path($data['file'] ?? null);
                $user = Auth::user();
                try {
                    $statement = $files->store(Records::company(), $this->statementKind() ?? '2b', (string) Storage::disk('local')->get($path),
                        (string) ($data['file_name'] ?? 'gst.json'), $this->return_month ?? ReturnPeriod::make(null)->month(), $user instanceof User ? $user : null);
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                } finally {
                    Storage::disk('local')->delete($path);
                }
                $this->return_month = $statement->month;
                $this->match = null;
                Notification::make()->success()->title($statement->lines()->count().' bills read for '.ReturnPeriod::make($statement->month)->label().'.')->send();
            });
    }
}
