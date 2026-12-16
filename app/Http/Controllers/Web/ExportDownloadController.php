<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Export;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Download of a company data ZIP by its signed link (the signature is the permission, like a shared invoice link). */
final class ExportDownloadController extends Controller
{
    public function __invoke(int $export): StreamedResponse
    {
        $record = Export::withoutGlobalScopes()->find($export);
        abort_unless($record !== null && $record->isDownloadable() && Storage::disk('local')->exists((string) $record->file_path), 404);

        return Storage::disk('local')->download((string) $record->file_path, basename((string) $record->file_path));
    }
}
