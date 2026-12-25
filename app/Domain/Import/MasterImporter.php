<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Actions\Masters\LedgerActions;
use App\Actions\Masters\ProductActions;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstinValidator;
use App\Enums\PartyType;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Models\AccountGroup;
use App\Models\GstRate;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\State;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Excel import of masters (module 21, T-120): clients, suppliers, products, ledgers.
 * Two steps: validate() stores a preview + row errors, commit() writes valid rows
 * through the same Actions the forms use.
 */
final class MasterImporter
{
    public const TYPES = ['clients', 'suppliers', 'products', 'ledgers'];

    public const MAX_ROWS = 5000;

    /** Column headings => internal field, per type. */
    private const COLUMNS = [
        'party' => [
            'Firm Name' => 'name', 'Address' => 'address', 'City' => 'city', 'State' => 'state', 'Pincode' => 'pincode',
            'GSTIN' => 'gstin', 'PAN' => 'pan', 'Mobile' => 'mobile', 'Email' => 'email', 'Opening Balance' => 'opening_balance',
            'Dr/Cr' => 'opening_type', 'Credit Days' => 'credit_days', 'Credit Limit' => 'credit_limit',
        ],
        'products' => [
            'Name' => 'name', 'Code' => 'code', 'Category' => 'category', 'Type' => 'type', 'Unit' => 'unit', 'HSN/SAC' => 'hsn_sac',
            'GST %' => 'gst_rate', 'Purchase Rate' => 'purchase_rate', 'Sales Rate' => 'sales_rate', 'Opening Qty' => 'opening_qty',
            'Opening Rate' => 'opening_rate', 'Min Stock' => 'min_stock_alert', 'Description' => 'description',
        ],
        'ledgers' => [
            'Name' => 'name', 'Group' => 'group', 'Opening Balance' => 'opening_balance', 'Dr/Cr' => 'opening_type',
            'GSTIN' => 'gstin', 'State' => 'state', 'Mobile' => 'mobile',
        ],
    ];

    private const SAMPLES = [
        'party' => ['Shree Traders', '12 MG Road', 'Ahmedabad', 'Gujarat', '380001', '24AAPFU0939F1Z1', '', '9876543210', 'shree@example.com', '5000', 'Dr', '30', '100000'],
        'products' => ['Steel Bolt 10mm', 'SB10', 'Hardware', 'Goods', 'NOS', '7318', '18', '8', '12', '500', '8', '50', 'Zinc plated, pack of 100'],
        'ledgers' => ['HDFC Bank', 'Bank Accounts', '25000', 'Dr', '', '', ''],
    ];

    private ?string $currentType = null;

    public function __construct(private readonly LedgerActions $ledgers, private readonly ProductActions $products) {}

    /** @return array<string, string> heading => field */
    public static function columns(string $type): array
    {
        return self::COLUMNS[in_array($type, ['clients', 'suppliers'], true) ? 'party' : $type];
    }

    /** @return list<string> */
    public static function sample(string $type): array
    {
        return self::SAMPLES[in_array($type, ['clients', 'suppliers'], true) ? 'party' : $type];
    }

    /** Parse the stored file, validate every row and save summary + errors on the import. */
    public function validate(Import $import): Import
    {
        [$rows, $errors] = $this->parse($import);
        $import->forceFill([
            'status' => 'validated',
            'summary' => array_merge($import->summary ?? [], [
                'total' => count($rows),
                'valid' => count(array_filter($rows, fn ($r) => $r['ok'])),
                'invalid' => count(array_filter($rows, fn ($r) => ! $r['ok'])),
                'existing' => count(array_filter($rows, fn ($r) => $r['existing_id'] !== null)),
                'preview' => array_map(fn ($r) => ['row' => $r['row'], 'ok' => $r['ok'], 'existing' => $r['existing_id'] !== null] + $r['raw'], array_slice($rows, 0, 50)),
            ]),
            'errors' => $errors,
        ])->save();

        return $import;
    }

    /** Write rows. all_or_nothing: any error rolls everything back. valid_only: skip bad rows. */
    public function commit(Import $import): Import
    {
        if ($import->status === 'committed') {
            throw new DomainException('This import was already committed.', 'IMPORT_ALREADY_COMMITTED');
        }
        [$rows, $errors] = $this->parse($import);
        $this->currentType = $import->type;
        $onExisting = $import->summary['on_existing'] ?? 'skip';
        $allOrNothing = $import->mode === 'all_or_nothing';

        if ($allOrNothing && $errors !== []) {
            $import->forceFill(['status' => 'failed', 'errors' => $errors])->save();
            throw new DomainException('The file has errors; nothing was imported.', 'IMPORT_HAS_ERRORS', ['file' => [count($errors).' error(s) found.']]);
        }

        $created = $updated = $skipped = 0;
        $run = function () use ($rows, $onExisting, $allOrNothing, &$errors, &$created, &$updated, &$skipped): void {
            foreach ($rows as $row) {
                if (! $row['ok']) {
                    $skipped++;

                    continue;
                }
                if ($row['existing_id'] !== null && $onExisting === 'skip') {
                    $skipped++;

                    continue;
                }
                try {
                    DB::transaction(fn () => $this->write($row), attempts: 1);
                    $row['existing_id'] !== null ? $updated++ : $created++;
                } catch (DomainException $e) {
                    if ($allOrNothing) {
                        throw $e;
                    }
                    $errors[] = ['row' => $row['row'], 'column' => array_key_first($e->errors) ?? '', 'message' => $e->getMessage()];
                    $skipped++;
                }
            }
        };

        try {
            $allOrNothing ? DB::transaction($run) : $run();
        } catch (DomainException $e) {
            $import->forceFill(['status' => 'failed', 'errors' => array_merge($errors, [['row' => 0, 'column' => '', 'message' => $e->getMessage()]])])->save();
            throw $e;
        }

        // Nothing written because every valid name already exists and "skip" was chosen: keep the
        // checked file open so the user can pick "update" and commit again (web and app, Akash 21-22 Dec).
        $reopen = $created + $updated === 0 && $onExisting === 'skip'
            && (int) ($import->summary['existing'] ?? 0) > 0;
        $import->forceFill([
            'status' => $reopen ? 'validated' : 'committed',
            'summary' => array_merge($import->summary ?? [], compact('created', 'updated', 'skipped')),
            'errors' => $errors,
        ])->save();

        return $import;
    }

    /** Use the mode and "if name exists" choice the user has on screen when they commit (null = keep). */
    public static function applyChoices(Import $import, ?string $mode, ?string $onExisting): Import
    {
        $import->forceFill([
            'mode' => in_array($mode, ['valid_only', 'all_or_nothing'], true) ? $mode : $import->mode,
            'summary' => array_merge($import->summary ?? [], [
                'on_existing' => in_array($onExisting, ['skip', 'update'], true) ? $onExisting : ($import->summary['on_existing'] ?? 'skip'),
            ]),
        ])->save();

        return $import;
    }

    /**
     * @return array{0: list<array{row:int, ok:bool, existing_id:?int, raw:array<string,mixed>, data:array<string,mixed>}>, 1: list<array{row:int, column:string, message:string}>}
     */
    private function parse(Import $import): array
    {
        $sheets = Excel::toArray(new class implements ToArray
        {
            public function array(array $array): void {}
        }, $import->file_path, 'local');
        $sheet = $sheets[0] ?? [];
        if ($sheet === []) {
            throw new DomainException('The file is empty.', 'VALIDATION_FAILED', ['file' => ['The file is empty.']]);
        }

        $columns = self::columns($import->type);
        $lookup = [];
        foreach ($columns as $heading => $field) {
            $lookup[self::key($heading)] = $field;
        }
        $map = [];
        foreach (array_shift($sheet) as $i => $heading) {
            $k = self::key((string) $heading);
            if (isset($lookup[$k])) {
                $map[$i] = $lookup[$k];
            }
        }
        if (! in_array('name', $map, true)) {
            throw new DomainException('Use the downloaded template: the name column is missing.', 'VALIDATION_FAILED', ['file' => ['Header row does not match the template.']]);
        }
        if (count($sheet) > self::MAX_ROWS) {
            throw new DomainException('Too many rows (max '.self::MAX_ROWS.').', 'VALIDATION_FAILED', ['file' => ['Too many rows.']]);
        }

        $rows = $errors = [];
        $seen = [];
        foreach ($sheet as $n => $cells) {
            $raw = [];
            foreach ($map as $i => $field) {
                $raw[$field] = self::cell($cells[$i] ?? null);
            }
            if (array_filter($raw, fn ($v) => $v !== null) === [] || ($raw['name'] ?? null) === self::sample($import->type)[0]) {
                continue; // blank line or the template's example row
            }
            $rowNo = $n + 2;
            [$data, $rowErrors, $existingId] = $this->prepare($import->type, $raw);

            $nameKey = mb_strtolower((string) ($raw['name'] ?? ''));
            if ($nameKey !== '' && isset($seen[$nameKey])) {
                $rowErrors['name'] = 'Duplicate of row '.$seen[$nameKey].' in this file.';
            }
            $seen[$nameKey] ??= $rowNo;

            foreach ($rowErrors as $col => $msg) {
                $errors[] = ['row' => $rowNo, 'column' => $col, 'message' => $msg];
            }
            $rows[] = ['row' => $rowNo, 'ok' => $rowErrors === [], 'existing_id' => $existingId, 'raw' => $raw, 'data' => $data];
        }

        return [$rows, $errors];
    }

    /** @return array{0: array<string,mixed>, 1: array<string,string>, 2: ?int} */
    private function prepare(string $type, array $raw): array
    {
        $errors = [];
        $data = array_filter($raw, fn ($v) => $v !== null);
        unset($data['state'], $data['group'], $data['category'], $data['unit']);

        if (isset($raw['state'])) {
            $state = self::findState((string) $raw['state']);
            $state ? $data['state_id'] = $state->id : $errors['state'] = 'Unknown state "'.$raw['state'].'".';
        } elseif (isset($raw['gstin'])) {
            // No state given: take it from the GSTIN's first two digits, as the forms do.
            $code = substr((string) GstinValidator::normalize((string) $raw['gstin']), 0, 2);
            $fromGstin = ctype_digit($code) ? State::query()->where('gst_code', $code)->first() : null;
            if ($fromGstin) {
                $data['state_id'] = $fromGstin->id;
            }
        }
        if (isset($data['opening_type'])) {
            $data['opening_type'] = strtolower(substr((string) $data['opening_type'], 0, 2));
            if (! in_array($data['opening_type'], ['dr', 'cr'], true)) {
                $errors['opening_type'] = 'Dr/Cr must be Dr or Cr.';
            }
        }
        if (isset($data['gstin'])) {
            $data['gstin'] = GstinValidator::normalize((string) $data['gstin']);
            $stateCode = isset($data['state_id']) ? State::query()->whereKey($data['state_id'])->value('gst_code') : null;
            $gstErrors = GstinValidator::errors((string) $data['gstin'], $stateCode);
            if ($gstErrors !== []) {
                $errors['gstin'] = $gstErrors[0];
            }
        }

        if ($type === 'products') {
            $data['type'] = strtolower((string) ($raw['type'] ?? 'goods')) === 'service' ? 'service' : 'goods';
            if (isset($data['gst_rate']) && is_numeric($data['gst_rate']) && (float) $data['gst_rate'] > 0 && (float) $data['gst_rate'] < 1) {
                $data['gst_rate'] = rtrim(rtrim(number_format((float) $data['gst_rate'] * 100, 2, '.', ''), '0'), '.'); // 18% cell read as 0.18
            }
            $unit = isset($raw['unit']) ? Unit::query()->where('code', (string) $raw['unit'])->orWhere('name', (string) $raw['unit'])->first() : null;
            $unit ? $data['unit_id'] = $unit->id : $errors['unit'] = 'Unknown unit "'.($raw['unit'] ?? '').'".';
            if (isset($raw['category'])) {
                $data['category_name'] = (string) $raw['category'];
                $data['category_id'] = 0; // placeholder for validation; resolved on write
            }
            $rules = ProductController::rules();
            unset($rules['category_id']);
        } else {
            if ($type === 'ledgers') {
                $group = isset($raw['group']) ? AccountGroup::query()->where('name', (string) $raw['group'])->first() : null;
                $group ? $data['group_id'] = $group->id : $errors['group'] = 'Unknown group "'.($raw['group'] ?? '').'".';
            }
            $rules = LedgerController::rules($type !== 'ledgers');
            unset($rules['group_id']);
        }

        $v = Validator::make($data, $rules);
        $columnFor = ['state_id' => 'state', 'unit_id' => 'unit', 'group_id' => 'group'];
        foreach ($v->errors()->messages() as $field => $messages) {
            $errors[$columnFor[$field] ?? $field] ??= $messages[0];
        }
        if ($type === 'products' && isset($data['gst_rate']) && ! VoucherService::isAllowedRate((string) $data['gst_rate'])) {
            $errors['gst_rate'] ??= 'GST % must be one of: '.implode(', ', array_keys(GstRate::options())).'. Add other rates in GST tax masters.';
        }

        $existing = $type === 'products'
            ? Product::query()->where('name', (string) ($raw['name'] ?? ''))->first()
            : Ledger::query()->where('name', (string) ($raw['name'] ?? ''))->first();
        if ($existing instanceof Ledger && in_array($type, ['clients', 'suppliers'], true)) {
            $want = $type === 'clients' ? PartyType::Customer : PartyType::Supplier;
            if ($existing->party_type !== $want) {
                $errors['name'] ??= 'A ledger with this name exists and is not a '.($type === 'clients' ? 'client' : 'supplier').'.';
            }
        }

        return [$data, $errors, $existing?->id];
    }

    /** @param array{row:int, existing_id:?int, data:array<string,mixed>} $row */
    private function write(array $row): void
    {
        $data = $row['data'];
        unset($data['category_id']);
        if (isset($data['category_name'])) {
            $data['category_id'] = ProductCategory::query()->firstOrCreate(['name' => $data['category_name']])->id;
            unset($data['category_name']);
        }
        if (isset($data['unit_id'])) {
            foreach (['gst_rate', 'purchase_rate', 'sales_rate', 'opening_qty', 'opening_rate', 'min_stock_alert'] as $k) {
                if (isset($data[$k])) {
                    $data[$k] = (string) $data[$k];
                }
            }
            $product = $row['existing_id'] ? Product::query()->findOrFail($row['existing_id']) : null;
            if ($product === null) {
                // A deleted product with this name: bring it back instead of failing with "already exists".
                $product = Product::onlyTrashed()->where('name', (string) $data['name'])->first();
                $product?->restore();
            }
            $this->products->save($data, $product);

            return;
        }
        $existing = $row['existing_id'] ? Ledger::query()->findOrFail($row['existing_id']) : null;
        if ($existing === null) {
            // A deleted client/supplier/ledger with this name: bring it back instead of failing with "already exists".
            $existing = Ledger::onlyTrashed()->where('name', (string) $data['name'])->first();
            $existing?->restore();
        }
        $party = match ($this->currentType) {
            'clients' => PartyType::Customer,
            'suppliers' => PartyType::Supplier,
            default => null,
        };
        $this->ledgers->save($data, $existing, $party);
    }

    /** A state by GST code ("24", "7"), name ("Gujarat") or "24-Gujarat" / "Gujarat (24)". */
    private static function findState(string $value): ?State
    {
        $v = trim($value);
        if (preg_match('/^\d{1,2}$/', $v)) {
            return State::query()->where('gst_code', str_pad($v, 2, '0', STR_PAD_LEFT))->first();
        }
        $byName = State::query()->where('name', $v)->first();
        if ($byName !== null) {
            return $byName;
        }
        if (preg_match('/(?:^|\D)(\d{2})(?:\D|$)/', $v, $m)) {
            return State::query()->where('gst_code', $m[1])->first();
        }

        return null;
    }

    private static function key(string $heading): string
    {
        return preg_replace('/[^a-z0-9%]/', '', strtolower(trim($heading))) ?? '';
    }

    private static function cell(mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        if (is_float($v)) {
            $v = floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        }
        $v = (string) preg_replace('/^[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+|[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+$/u', '', (string) $v);
        if ($v === '') {
            return null;
        }

        return $v;
    }
}
