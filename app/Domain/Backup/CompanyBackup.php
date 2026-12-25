<?php

declare(strict_types=1);

namespace App\Domain\Backup;

use App\Models\Company;
use App\Models\FinancialYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use ZipArchive;

/**
 * Company data download (module 20, "Backup (subscriber download)"): a ZIP with one Excel file per master,
 * vouchers, voucher lines and ledger entries, plus company.json. The data folder holds the same records for a restore
 * (T-244); its manifest is signed, so CompanyRestore only takes files made here and not changed since.
 * For one financial year only that year's entries go in (BackupData).
 */
final class CompanyBackup
{
    /** Version of the restorable data. */
    public const FORMAT = 1;

    /** Company images that go along. */
    public const IMAGES = ['logo_path', 'signature_path', 'invoice_qr_path'];

    /** File name in the ZIP => table. @var array<string, string> */
    public const TABLES = [
        'account-groups' => 'account_groups',
        'ledgers' => 'ledgers',
        'units' => 'units',
        'product-categories' => 'product_categories',
        'products' => 'products',
        'salesmen' => 'salesmen',
        'gst-tax-masters' => 'gst_rates',
        'financial-years' => 'financial_years',
        'voucher-series' => 'voucher_series',
        'vouchers' => 'vouchers',
        'voucher-lines' => 'voucher_items',
        'ledger-entries' => 'ledger_entries',
        'bill-references' => 'bill_references',
        'stock-movements' => 'stock_movements',
        'e-way-bills' => 'eway_bills',
        'e-invoices' => 'e_invoices',
    ];

    /** Builds the ZIP on the local disk and returns its path there. */
    public function build(Company $company, ?FinancialYear $year = null): string
    {
        $data = new BackupData($company, $year);
        $dir = 'exports/'.$company->id;
        $path = $dir.'/'.Str::slug($company->name).($year ? '-fy-'.$year->label : '-data').'-'.now()->format('Y-m-d-His').'-'.Str::lower(Str::random(8)).'.zip';
        $disk = Storage::disk('local');
        $disk->makeDirectory($dir);

        $zip = new ZipArchive;
        if ($zip->open($disk->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the backup file.');
        }
        $counts = [];
        foreach (self::TABLES as $file => $table) {
            $columns = array_values(array_diff(Schema::getColumnListing($table), ['company_id']));
            $query = $data->query($table);
            if ($table === 'units') {
                $query = DB::query()->fromSub($query, 'units')->orderBy('id');
            }
            $counts[$file] = (clone $query)->count();
            $zip->addFromString($file.'.xlsx', Excel::raw(new TableSheet($query, $columns), ExcelFormat::XLSX));
        }
        $zip->addFromString('company.json', (string) json_encode($this->summary($company, $counts, $year), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('README.txt', $this->readme($company, $year));
        $files = $this->addData($zip, $company, $data, $year);
        $zip->close();
        array_map(unlink(...), $files);

        return $path;
    }

    /**
     * The restorable part: one line of JSON per record, the images, and a signed manifest.
     *
     * @return list<string> temporary files to remove once the ZIP is closed
     */
    private function addData(ZipArchive $zip, Company $company, BackupData $data, ?FinancialYear $year): array
    {
        $manifest = [
            'format' => self::FORMAT, 'kind' => $year ? 'year' : 'company', 'year' => $year?->label, 'created_at' => now()->toIso8601String(),
            'company' => ['books_begin_date' => $data->booksBegin()] + collect($company->getAttributes())
                ->only(['name', 'address', 'city', 'state_id', 'pincode', 'gstin', 'pan', 'mobile', 'email', 'gst_registration_type', 'settings'])->all(),
            'files' => [], 'rows' => [],
        ];
        $temporary = [];
        foreach (BackupData::TABLES as $table) {
            $path = (string) tempnam(sys_get_temp_dir(), 'bak');
            $temporary[] = $path;
            $handle = fopen($path, 'wb') ?: throw new \RuntimeException('Could not write the backup file.');
            $count = 0;
            foreach ($data->rows($table) as $row) {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                $count++;
            }
            fclose($handle);
            $manifest['rows'][$table] = $count;
            $manifest['files']["data/{$table}.ndjson"] = ['sha256' => hash_file('sha256', $path), 'size' => filesize($path)];
            $zip->addFile($path, "data/{$table}.ndjson");
        }
        foreach (self::IMAGES as $column) {
            $image = (string) $company->getAttribute($column);
            if ($image !== '' && Storage::disk('local')->exists($image)) {
                $body = (string) Storage::disk('local')->get($image);
                $name = "data/{$column}.".(pathinfo($image, PATHINFO_EXTENSION) ?: 'png');
                $manifest['files'][$name] = ['sha256' => hash('sha256', $body), 'size' => strlen($body)];
                $zip->addFromString($name, $body);
            }
        }
        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $zip->addFromString('data/manifest.json', $json);
        $zip->addFromString('data/manifest.sig', self::sign($json));

        return $temporary;
    }

    public static function sign(string $manifest): string
    {
        return hash_hmac('sha256', 'company-backup|'.$manifest, (string) config('app.key'));
    }

    /** @param array<string, int> $counts @return array<string, mixed> */
    private function summary(Company $company, array $counts, ?FinancialYear $year): array
    {
        $details = collect($company->getAttributes())
            ->except(['account_id', 'logo_path', 'signature_path', 'invoice_qr_path', 'deleted_at'])
            ->map(fn ($value, string $key) => $key === 'settings' && is_string($value) ? json_decode($value, true) : $value)
            ->all();

        return [
            'exported_at' => now()->toIso8601String(),
            'app' => 'Aristo: Billing & GST',
            'financial_year' => $year->label ?? 'all',
            'company' => $details,
            'state' => $company->state?->name,
            'rows' => $counts,
        ];
    }

    private function readme(Company $company, ?FinancialYear $year): string
    {
        return ($year ? "Financial year {$year->label} of {$company->name}" : "Company data for {$company->name}").', exported '.now()->format('d-m-Y h:i A').".\n\n"
            ."Each .xlsx file holds one kind of record. Ids link the files together: for example ledgers.group_id\n"
            ."is an id in account-groups.xlsx, and voucher-lines.voucher_id is an id in vouchers.xlsx.\n"
            ."company.json has the company details, settings and the number of rows in each file.\n\n"
            ."To put this data back, open Tools & utilities > Restore and upload this ZIP file as it is. It becomes a new\n"
            ."company; your present data is not touched. A file that was changed can not be restored.\n";
    }
}
