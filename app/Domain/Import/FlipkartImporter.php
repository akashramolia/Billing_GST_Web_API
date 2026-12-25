<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Models\Import;

/** Flipkart's monthly sales report, one file with sales and returns told apart by Event Type (T-267, Akash 25 Dec). */
final class FlipkartImporter extends OnlineSalesImporter
{
    public const TYPE = 'flipkart';

    public const NAME = 'Flipkart';

    public const PARTY = 'Online Selling Through Flipkart';

    protected const PREFIX = 'FK';

    protected function files(Import $import, array &$problems, array &$notes): array
    {
        $file = OnlineSalesFile::flipkart($import->file_path);
        $problems = array_merge($problems, $file->problems);
        $notes = array_merge($notes, $file->notes);

        return [['label' => 'Sales Report', 'rows' => $file->rows]];
    }
}
