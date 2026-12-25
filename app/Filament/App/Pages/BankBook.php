<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\BankStatements\BankStatementService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Accounting menu → Bank Book: every entry of every bank account, with the statement import for admins (module 25, T-231). */
class BankBook extends Reports
{
    protected static ?string $slug = 'bank-book';

    protected static ?string $navigationLabel = 'Bank Book';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 20;

    public static function shouldRegisterNavigation(): bool
    {
        return true;
    }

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
        return 'Accounting';
    }

    public function sectionName(): string
    {
        return 'Bank Book';
    }

    public function mainButton(): ?array
    {
        return BankStatementService::allowed() ? [
            'label' => 'Import bank statement', 'icon' => 'heroicon-o-document-arrow-up',
            'url' => ImportBankStatement::getUrl(array_filter(['account' => $this->ledger_id])),
        ] : null;
    }
}
