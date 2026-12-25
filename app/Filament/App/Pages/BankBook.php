<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\BankStatements\BankStatementService;

/** Reports → Registers → Bank book: every entry of every bank account, with the statement import for admins (module 25, T-231). */
class BankBook extends Reports
{
    protected static ?string $slug = 'bank-book';

    public static function sectionKeys(): array
    {
        return ['bank-book'];
    }

    public function reportKey(): string
    {
        return 'bank-book';
    }

    public function pickerGroups(): array
    {
        return [];
    }

    public function menuName(): string
    {
        return 'Reports';
    }

    public function sectionName(): string
    {
        return 'Registers › Bank book';
    }

    public function mainButton(): ?array
    {
        return BankStatementService::allowed() ? [
            'label' => 'Import bank statement', 'icon' => 'heroicon-o-document-arrow-up',
            'url' => ImportBankStatement::getUrl(array_filter(['account' => $this->ledger_id])),
        ] : null;
    }
}
