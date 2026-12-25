<?php

declare(strict_types=1);

namespace App\Actions\Export;

use App\Domain\Backup\TableSheet;
use App\Domain\Import\MasterImporter;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Masters and entries as one Excel file with a sheet for each kind (module 20). The clients, suppliers, ledgers and
 * products sheets have the headings of the Excel import, so an exported sheet can be imported again.
 */
final class ExcelExportActions
{
    /** Sheets in file order. */
    public const SHEETS = [
        'clients' => 'Clients', 'suppliers' => 'Suppliers', 'ledgers' => 'Ledgers', 'account_groups' => 'Accounting groups',
        'products' => 'Products', 'product_categories' => 'Product categories', 'entries' => 'Entries', 'entry_items' => 'Entry items',
    ];

    /** Sheets that take the dates. */
    public const DATED = ['entries', 'entry_items'];

    public const MAX_DAYS = 400;

    /** Heading => column of the sheets that the import does not know. */
    private const COLUMNS = [
        'account_groups' => ['Name' => 'account_groups.name', 'Under' => 'parents.name', 'Nature' => 'account_groups.nature'],
        'product_categories' => ['Name' => 'product_categories.name', 'Under' => 'parents.name'],
        'entries' => ['Date' => 'vouchers.date', 'Type' => 'vouchers.voucher_type', 'Number' => 'vouchers.voucher_number', 'Party' => 'ledgers.name', 'GSTIN' => 'vouchers.billing_gstin',
            'Reference No' => 'vouchers.reference_no', 'Taxable' => 'vouchers.taxable_total', 'CGST' => 'vouchers.cgst_total', 'SGST' => 'vouchers.sgst_total', 'IGST' => 'vouchers.igst_total',
            'Round Off' => 'vouchers.round_off', 'Total' => 'vouchers.grand_total', 'Status' => 'vouchers.status', 'Narration' => 'vouchers.narration'],
        'entry_items' => ['Date' => 'vouchers.date', 'Type' => 'vouchers.voucher_type', 'Number' => 'vouchers.voucher_number', 'Party' => 'ledgers.name', 'Product' => 'products.name',
            'Ledger' => 'line_ledgers.name', 'Description' => 'voucher_items.description', 'HSN/SAC' => 'voucher_items.hsn_sac', 'Qty' => 'voucher_items.qty', 'Unit' => 'units.code',
            'Rate' => 'voucher_items.rate', 'Discount' => 'voucher_items.discount_amount', 'Taxable' => 'voucher_items.taxable_amount', 'GST %' => 'voucher_items.gst_rate',
            'CGST' => 'voucher_items.cgst_amount', 'SGST' => 'voucher_items.sgst_amount', 'IGST' => 'voucher_items.igst_amount', 'Total' => 'voucher_items.line_total', 'Status' => 'vouchers.status'],
    ];

    /**
     * @param  array<string, mixed>  $input  sheets (none = all), from, to
     *
     * @throws ValidationException
     */
    public function download(Company $company, ?User $user, array $input): StreamedResponse
    {
        $chosen = array_values(array_intersect(array_keys(self::SHEETS), (array) ($input['sheets'] ?? [])) ?: array_keys(self::SHEETS));
        $dated = array_intersect(self::DATED, $chosen) !== [];
        $data = Validator::make($input, [
            'sheets' => ['nullable', 'array'],
            'sheets.*' => ['string', Rule::in(array_keys(self::SHEETS))],
            'from' => [$dated ? 'required' : 'nullable', 'date'],
            'to' => [$dated ? 'required' : 'nullable', 'date', 'after_or_equal:from'],
        ])->validate();
        $from = CarbonImmutable::parse($data['from'] ?? 'today')->startOfDay();
        $to = CarbonImmutable::parse($data['to'] ?? 'today')->startOfDay();
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Pick at most one financial year at a time.']);
        }

        set_time_limit(300);
        $sheets = array_map(fn (string $sheet): TableSheet => $this->sheet($company, $sheet, $from, $to), $chosen);
        $file = Excel::raw(new class($sheets) implements Export, WithMultipleSheets
        {
            /** @param list<TableSheet> $sheets */
            public function __construct(private readonly array $sheets) {}

            /** @return list<TableSheet> */
            public function sheets(): array
            {
                return $this->sheets;
            }
        }, ExcelFormat::XLSX);
        activity()->performedOn($company)->causedBy($user)
            ->withProperties(['sheets' => $chosen] + ($dated ? ['from' => $from->toDateString(), 'to' => $to->toDateString()] : []))->log('data exported as Excel');
        $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $company->name), '-') ?: 'Company';

        return response()->streamDownload(function () use ($file): void {
            echo $file;
        }, "Data-Excel-{$name}-".now()->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function sheet(Company $company, string $sheet, CarbonImmutable $from, CarbonImmutable $to): TableSheet
    {
        $columns = self::COLUMNS[$sheet] ?? array_map(fn (string $field): string => match ($field) {
            'state' => 'states.name', 'group' => 'account_groups.name', 'category' => 'product_categories.name', 'unit' => 'units.code',
            default => ($sheet === 'products' ? 'products.' : 'ledgers.').$field,
        }, MasterImporter::columns($sheet));
        $query = match ($sheet) {
            'clients', 'suppliers', 'ledgers' => DB::table('ledgers')->leftJoin('states', 'states.id', '=', 'ledgers.state_id')
                ->join('account_groups', 'account_groups.id', '=', 'ledgers.group_id')->whereNull('ledgers.deleted_at')
                ->when($sheet === 'ledgers', fn (Builder $q) => $q->whereNull('ledgers.party_type'), fn (Builder $q) => $q->where('ledgers.party_type', $sheet === 'clients' ? 'customer' : 'supplier')),
            'products' => DB::table('products')->leftJoin('units', 'units.id', '=', 'products.unit_id')
                ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')->whereNull('products.deleted_at'),
            'account_groups', 'product_categories' => DB::table($sheet)->leftJoin($sheet.' as parents', fn (JoinClause $j) => $j->on('parents.id', '=', $sheet.'.parent_id')->on('parents.company_id', '=', $sheet.'.company_id')),
            'entries' => DB::table('vouchers')->leftJoin('ledgers', 'ledgers.id', '=', 'vouchers.party_ledger_id'),
            default => DB::table('voucher_items')->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')
                ->leftJoin('ledgers', 'ledgers.id', '=', 'vouchers.party_ledger_id')->leftJoin('ledgers as line_ledgers', 'line_ledgers.id', '=', 'voucher_items.ledger_id')
                ->leftJoin('products', 'products.id', '=', 'voucher_items.product_id')->leftJoin('units', 'units.id', '=', 'voucher_items.unit_id'),
        };
        $entries = in_array($sheet, self::DATED, true);
        $table = $entries ? 'vouchers' : (string) $query->from;
        $query->where($table.'.company_id', $company->id)
            ->when($entries, fn (Builder $q) => $q->whereBetween('vouchers.date', [$from->toDateString(), $to->toDateString()])->orderBy('vouchers.date')->orderBy('vouchers.id')
                ->when($sheet === 'entry_items', fn (Builder $q) => $q->orderBy('voucher_items.line_no')->orderBy('voucher_items.id')))
            ->unless($entries, fn (Builder $q) => $q->orderBy($table.'.name')->orderBy($table.'.id'));
        foreach ($columns as $heading => $column) {
            $query->addSelect($column.' as '.$heading);
        }

        return new TableSheet($query, array_keys($columns), self::SHEETS[$sheet], fn (string $heading, mixed $value): mixed => match ($heading) {
            'Type' => is_string($value) ? VoucherType::tryFrom($value)?->label() ?? ucfirst($value) : $value,
            'Dr/Cr' => ucfirst((string) $value),
            'Nature', 'Status' => ucfirst((string) $value),
            'Date' => $value === null ? null : CarbonImmutable::parse((string) $value)->format('d-m-Y'),
            default => $value,
        });
    }
}
