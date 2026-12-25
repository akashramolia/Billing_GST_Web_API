<?php

declare(strict_types=1);

namespace App\Domain\Backup;

use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Puts a backup ZIP back as a new company of the signed-in user (module 20, T-244). It never touches an existing company.
 * The file must carry our own signature, so the ledger and stock rows are exactly the ones PostingEngine once wrote; they
 * are copied with new ids, not posted again (the one exception to RULES B2).
 */
final class CompanyRestore
{
    private const BAD = 'This is not a backup file of this software. Upload the ZIP file from "Backup" as it was downloaded, without opening or changing it.';

    /** Columns that point to another record: table => [column => table]. Records missing from the file become empty. */
    private const LINKS = [
        'account_groups' => ['parent_id' => 'account_groups'],
        'product_categories' => ['parent_id' => 'product_categories'],
        'products' => ['category_id' => 'product_categories', 'unit_id' => 'units'],
        'voucher_series' => ['financial_year_id' => 'financial_years'],
        'ledgers' => ['group_id' => 'account_groups'],
        'vouchers' => ['financial_year_id' => 'financial_years', 'series_id' => 'voucher_series', 'party_ledger_id' => 'ledgers', 'salesman_id' => 'salesmen',
            'cash_bank_ledger_id' => 'ledgers', 'main_ledger_id' => 'ledgers', 'original_voucher_id' => 'vouchers', 'billed_in_id' => 'vouchers'],
        'voucher_items' => ['voucher_id' => 'vouchers', 'product_id' => 'products', 'ledger_id' => 'ledgers', 'unit_id' => 'units'],
        'ledger_entries' => ['financial_year_id' => 'financial_years', 'voucher_id' => 'vouchers', 'ledger_id' => 'ledgers'],
        'bill_references' => ['ledger_id' => 'ledgers', 'voucher_id' => 'vouchers', 'against_id' => 'bill_references'],
        'stock_movements' => ['product_id' => 'products', 'voucher_id' => 'vouchers', 'voucher_item_id' => 'voucher_items'],
        'eway_bills' => ['voucher_id' => 'vouchers'],
        'e_invoices' => ['voucher_id' => 'vouchers'],
    ];

    private const NEWER = ['gst_rates', 'eway_bills', 'e_invoices'];

    private const CHUNK = 300;

    /** @var array<string, array<int, int>> table => old id => new id */
    private array $ids = [];

    private ?int $idStep = null;

    public function __construct(private readonly CurrentCompany $current, private readonly FifoStockService $fifo) {}

    /**
     * What is in the file, after checking the signature and every part of it.
     *
     * @return array{kind: string, year: ?string, created_at: string, company: array<string, mixed>, rows: array<string, int>, files: array<string, array{sha256: string, size: int}>, format: int}
     */
    public function read(string $zipPath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new DomainException(self::BAD, 'NOT_A_BACKUP');
        }
        try {
            $stat = $zip->statName('data/manifest.json');
            $json = $stat !== false && $stat['size'] < 1_000_000 ? $zip->getFromName('data/manifest.json') : false;
            $sig = $zip->getFromName('data/manifest.sig', 100);
            if ($json === false && $zip->locateName('company.json') !== false) {
                throw new DomainException('This backup was made before restore existed. Make a new backup and use that file.', 'OLD_BACKUP');
            }
            if ($json === false || $sig === false || ! hash_equals(CompanyBackup::sign($json), $sig)) {
                throw new DomainException(self::BAD, 'NOT_A_BACKUP');
            }
            /** @var array{kind: string, year: ?string, created_at: string, company: array<string, mixed>, rows: array<string, int>, files: array<string, array{sha256: string, size: int}>, format: int} $manifest */
            $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if ($manifest['format'] > CompanyBackup::FORMAT) {
                throw new DomainException('This backup was made by a newer version. Try again in a few minutes.', 'NEWER_BACKUP');
            }
            foreach ($manifest['files'] as $name => $file) {
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new DomainException(self::BAD, 'NOT_A_BACKUP');
                }
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream, $file['size'] + 1);
                fclose($stream);
                if (! hash_equals($file['sha256'], hash_final($hash))) {
                    throw new DomainException(self::BAD, 'NOT_A_BACKUP');
                }
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    public function restore(string $zipPath, User $user, string $name): Company
    {
        $manifest = $this->read($zipPath);
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::RDONLY);
        $images = [];
        try {
            return DB::transaction(function () use ($zip, $manifest, $user, $name, &$images): Company {
                $this->ids = [];
                $company = new Company(array_intersect_key($manifest['company'], array_flip(['address', 'city', 'state_id', 'pincode', 'gstin', 'pan', 'mobile', 'email', 'gst_registration_type', 'books_begin_date'])));
                $company->name = $name;
                $company->account_id = (int) $user->account_id;
                $company->save();

                foreach (BackupData::TABLES as $table) {
                    // Tables that came after the first backups: such a file gets the usual GST rates and nothing else.
                    if (in_array($table, self::NEWER, true) && ! isset($manifest['files']["data/{$table}.ndjson"])) {
                        if ($table === 'gst_rates') {
                            $this->current->runAs($company, CompanyProvisioner::createGstRates(...));
                        }

                        continue;
                    }
                    $this->table($zip, $table, $company, $user);
                }
                $settings = is_string($manifest['company']['settings'] ?? null) ? (array) json_decode($manifest['company']['settings'], true) : [];
                foreach (['default_sales_ledger_id', 'default_purchase_ledger_id'] as $k) {
                    $settings[$k] = isset($settings[$k]) ? $this->ids['ledgers'][(int) $settings[$k]] ?? null : null;
                }
                $company->settings = $settings;
                foreach (CompanyBackup::IMAGES as $column) {
                    foreach (array_keys($manifest['files']) as $file) {
                        if (str_starts_with($file, "data/{$column}.")) {
                            $path = 'companies/'.$company->id.'/'.Str::random(20).'.'.pathinfo($file, PATHINFO_EXTENSION);
                            Storage::disk('local')->put($path, (string) $zip->getFromName($file));
                            $images[] = $path;
                            $company->setAttribute($column, $path);
                        }
                    }
                }
                $company->save();
                $this->current->runAs($company, function (): void {
                    foreach (Product::withTrashed()->lazyById(200) as $product) {
                        $this->fifo->rebuild($product, true);
                    }
                });
                $this->check($company, $manifest['rows']);
                activity()->performedOn($company)->causedBy($user)->withProperties(['kind' => $manifest['kind'], 'year' => $manifest['year'], 'made' => $manifest['created_at']])->log('company restored from backup');

                return $company;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($images);

            throw $e;
        } finally {
            $zip->close();
        }
    }

    private function table(ZipArchive $zip, string $table, Company $company, User $user): void
    {
        $known = array_flip(Schema::getColumnListing($table)); // a column added or dropped since the backup is no problem
        $links = self::LINKS[$table] ?? [];
        $later = array_keys($links, $table, true); // links inside the same table are set once every row has its new id
        $selfLinks = [];
        $chunk = [];
        $stream = $zip->getStream("data/{$table}.ndjson") ?: throw new DomainException(self::BAD, 'NOT_A_BACKUP');
        while (($line = fgets($stream)) !== false) {
            /** @var array<string, mixed> $row */
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $id = (int) $row['id'];
            if ($table === 'units' && $row['is_global']) {
                $this->ids['units'][$id] = (int) (DB::table('units')->whereNull('company_id')->where('code', $row['code'])->value('id')
                    ?? throw new DomainException('Unit '.$row['code'].' of this backup does not exist any more.', 'RESTORE_UNIT'));

                continue;
            }
            foreach ($links as $column => $target) {
                if (($row[$column] ?? null) === null) {
                    continue;
                }
                if ($target === $table) {
                    $selfLinks[$column][$id] = (int) $row[$column];
                    $row[$column] = null;
                } else {
                    $row[$column] = $this->ids[$target][(int) $row[$column]] ?? null;
                }
            }
            foreach (['created_by', 'updated_by', 'locked_by'] as $column) {
                if (isset($row[$column])) {
                    $row[$column] = (int) $row[$column] === $user->id ? $user->id : null;
                }
            }
            $row = array_intersect_key($row, $known);
            unset($row['id']);
            if (isset($known['company_id'])) {
                $row['company_id'] = $company->id;
            }
            $chunk[] = [$id, $row];
            if (count($chunk) >= self::CHUNK) {
                $this->insert($table, $chunk);
                $chunk = [];
            }
        }
        $this->insert($table, $chunk);
        fclose($stream);

        foreach ($later as $column) {
            foreach ($selfLinks[$column] ?? [] as $id => $target) {
                DB::table($table)->where('id', $this->ids[$table][$id])->update([$column => $this->ids[$table][$target] ?? null]);
            }
        }
        if ($table === 'bill_references') {
            $this->relinkAllocations($company);
        }
    }

    /** Receipt and payment lines name the bills they pay by id. */
    private function relinkAllocations(Company $company): void
    {
        $lines = DB::table('voucher_items')->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')->where('vouchers.company_id', $company->id)
            ->whereNotNull('voucher_items.allocations')->select('voucher_items.id', 'voucher_items.allocations')->get();
        foreach ($lines as $line) {
            $allocations = array_map(function (array $a): array {
                if (isset($a['bill_reference_id'])) {
                    $a['bill_reference_id'] = $this->ids['bill_references'][(int) $a['bill_reference_id']] ?? null;
                }

                return $a;
            }, (array) json_decode((string) $line->allocations, true));
            DB::table('voucher_items')->where('id', $line->id)->update(['allocations' => json_encode($allocations)]);
        }
    }

    /**
     * Inserts rows together and notes their new ids. MySQL gives the rows of one INSERT consecutive ids and reports the first.
     *
     * @param  list<array{0: int, 1: array<string, mixed>}>  $rows  old id and values
     */
    private function insert(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->idStep ??= (int) (DB::selectOne('select @@auto_increment_increment as step')->step ?? 1);
        DB::table($table)->insert(array_column($rows, 1));
        $first = (int) DB::getPdo()->lastInsertId();
        foreach ($rows as $i => [$old]) {
            $this->ids[$table][$old] = $first + $i * $this->idStep;
        }
    }

    /** Every record arrived and the books balance; otherwise nothing is kept. @param array<string, int> $rows */
    private function check(Company $company, array $rows): void
    {
        foreach (['vouchers', 'ledger_entries', 'ledgers', 'products', 'stock_movements', 'bill_references'] as $table) {
            if (DB::table($table)->where('company_id', $company->id)->count() !== $rows[$table]) {
                throw new DomainException('The backup could not be restored completely. Nothing was changed.', 'RESTORE_INCOMPLETE');
            }
        }
        // Each voucher balances, and its entries sit on the right voucher.
        $wrong = DB::table('ledger_entries')->where('company_id', $company->id)->groupBy('voucher_id')->havingRaw('SUM(debit) <> SUM(credit)')->select('voucher_id')->first();
        $lost = DB::table('ledger_entries')->join('vouchers', 'vouchers.id', '=', 'ledger_entries.voucher_id')->where('ledger_entries.company_id', $company->id)->whereColumn('vouchers.company_id', '<>', 'ledger_entries.company_id')->exists();
        if ($wrong !== null || $lost) {
            throw new DomainException('The backup could not be restored: its entries do not balance. Nothing was changed.', 'RESTORE_UNBALANCED');
        }
    }
}
