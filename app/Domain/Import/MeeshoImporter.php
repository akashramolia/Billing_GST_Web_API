<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Domain\Exceptions\DomainException;
use App\Models\Import;
use Illuminate\Support\Facades\Storage;

/** Meesho's GST report: tcs_sales.xlsx and tcs_sales_return.xlsx (T-260). */
final class MeeshoImporter extends OnlineSalesImporter
{
    public const TYPE = 'meesho';

    public const NAME = 'Meesho';

    public const PARTY = 'Online Selling Through Meesho';

    protected const PREFIX = 'MS';

    /** The return file is kept next to the sales file. */
    public static function returnsPath(string $salesPath): string
    {
        return preg_replace('/\.xlsx$/', '', $salesPath).'-returns.xlsx';
    }

    protected function files(Import $import, array &$problems, array &$notes): array
    {
        $sales = OnlineSalesFile::meesho($import->file_path, false);
        $returnsPath = self::returnsPath($import->file_path);
        $returns = ($import->summary['has_returns'] ?? false) ? OnlineSalesFile::meesho($returnsPath, true) : null;
        $disk = Storage::disk('local');
        $sameFile = $returns !== null && $disk->get($import->file_path) === $disk->get($returnsPath);
        if ($sameFile || ($sales->hasReturnColumn && ! $returns?->hasReturnColumn)) {
            throw new DomainException(($sameFile ? 'Both files are the same.' : 'The file chosen for sales is the sales return file.').' Choose tcs_sales for sales and tcs_sales_return for returns.', 'VALIDATION_FAILED', ['file' => ['Choose the right file.']]);
        }
        $problems = array_merge($problems, $sales->problems, $returns->problems ?? []);

        return [['label' => 'Sales file', 'rows' => $sales->rows], ['label' => 'Return file', 'rows' => $returns->rows ?? []]];
    }
}
