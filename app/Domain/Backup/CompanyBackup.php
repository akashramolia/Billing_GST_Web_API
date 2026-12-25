<?php

declare(strict_types=1);

namespace App\Domain\Backup;

use App\Models\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use ZipArchive;

/**
 * Company data download (module 20, "Backup (subscriber download)"): a ZIP with one Excel file per master,
 * vouchers, voucher lines and ledger entries, plus company.json. Read-only; restore stays with support.
 */
final class CompanyBackup
{
    /** File name in the ZIP => table. @var array<string, string> */
    public const TABLES = [
        'account-groups' => 'account_groups',
        'ledgers' => 'ledgers',
        'units' => 'units',
        'product-categories' => 'product_categories',
        'products' => 'products',
        'salesmen' => 'salesmen',
        'financial-years' => 'financial_years',
        'voucher-series' => 'voucher_series',
        'vouchers' => 'vouchers',
        'voucher-lines' => 'voucher_items',
        'ledger-entries' => 'ledger_entries',
        'bill-references' => 'bill_references',
        'stock-movements' => 'stock_movements',
    ];

    /** Builds the ZIP on the local disk and returns its path there. */
    public function build(Company $company): string
    {
        $dir = 'exports/'.$company->id;
        $path = $dir.'/'.Str::slug($company->name).'-data-'.now()->format('Y-m-d-His').'-'.Str::lower(Str::random(8)).'.zip';
        $disk = Storage::disk('local');
        $disk->makeDirectory($dir);

        $zip = new ZipArchive;
        if ($zip->open($disk->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the backup file.');
        }
        $counts = [];
        foreach (self::TABLES as $file => $table) {
            $columns = array_values(array_diff(Schema::getColumnListing($table), ['company_id']));
            $query = $this->query($company, $table);
            $counts[$file] = (clone $query)->count();
            $zip->addFromString($file.'.xlsx', Excel::raw(new TableSheet($query, $columns), ExcelFormat::XLSX));
        }
        $zip->addFromString('company.json', (string) json_encode($this->summary($company, $counts), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('README.txt', $this->readme($company));
        $zip->close();

        return $path;
    }

    private function query(Company $company, string $table): Builder
    {
        return match ($table) {
            'voucher_items' => DB::table('voucher_items')
                ->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')
                ->where('vouchers.company_id', $company->id)
                ->select('voucher_items.*')->orderBy('voucher_items.id'),
            // Products may use the built-in units (no company) as well as the company's own.
            'units' => DB::table('units')->where(fn ($q) => $q->where('company_id', $company->id)->orWhereNull('company_id'))->orderBy('id'),
            default => DB::table($table)->where('company_id', $company->id)->orderBy('id'),
        };
    }

    /** @param array<string, int> $counts @return array<string, mixed> */
    private function summary(Company $company, array $counts): array
    {
        $details = collect($company->getAttributes())
            ->except(['account_id', 'logo_path', 'signature_path', 'deleted_at'])
            ->map(fn ($value, string $key) => $key === 'settings' && is_string($value) ? json_decode($value, true) : $value)
            ->all();

        return [
            'exported_at' => now()->toIso8601String(),
            'app' => 'Aristo: Billing & GST',
            'company' => $details,
            'state' => $company->state?->name,
            'rows' => $counts,
        ];
    }

    private function readme(Company $company): string
    {
        return "Company data for {$company->name}, exported ".now()->format('d-m-Y h:i A').".\n\n"
            ."Each .xlsx file holds one kind of record. Ids link the files together: for example ledgers.group_id\n"
            ."is an id in account-groups.xlsx, and voucher-lines.voucher_id is an id in vouchers.xlsx.\n"
            ."company.json has the company details, settings and the number of rows in each file.\n\n"
            ."This file is a copy for your records. To restore data into the app, contact support.\n";
    }
}
