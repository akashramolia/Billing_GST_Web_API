<?php

declare(strict_types=1);

namespace App\Domain\Reports;

/** A GST return that also comes as a file for the GST portal. */
interface PortalFileReport
{
    /** @param array<string, mixed> $filters @return array{name: string, json: string} */
    public function portalFile(array $filters): array;
}
