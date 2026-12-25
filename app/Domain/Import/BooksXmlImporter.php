<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Domain\Accounting\ItemInput;
use App\Domain\Accounting\PostingEngine;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherNumberService;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Domain\TallySync\BillCheck;
use App\Domain\TallySync\MasterApplier;
use App\Domain\TallySync\MasterReader;
use App\Domain\TallySync\TallyGroups;
use App\Domain\TallySync\TallyNames;
use App\Domain\TallySync\TallyOutbox;
use App\Domain\TallySync\TallyXml;
use App\Domain\TallySync\VoucherApplier;
use App\Domain\TallySync\VoucherMapper;
use App\Domain\TallySync\VoucherReader;
use App\Domain\TallySync\VoucherXml;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Import;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SimpleXMLElement;

/**
 * Everything in an XML export of an accounting program: groups, ledgers, stock items and entries of every kind
 * (module 21, T-272, Akash 25 Dec "import and export all type of XML"). It follows the rules of the Tally sync, through a
 * connection that exists only inside the transaction. The check does the whole import and takes it back, so what it
 * shows is what the import will do. Entries already in the books are never changed.
 */
final class BooksXmlImporter
{
    public const TYPE = 'books_xml';

    public const MAX_ENTRIES = 1000;

    private const PREVIEW_ROWS = 500;

    /** Order on one day: goods come in, then go out, then money settles the bills. */
    private const RANK = ['purchase' => 0, 'purchase_challan' => 0, 'stock_journal' => 1, 'sales' => 2, 'delivery_challan' => 2, 'proforma' => 2, 'credit_note' => 3, 'debit_note' => 3];

    public function __construct(
        private readonly MasterApplier $masters,
        private readonly VoucherService $vouchers,
        private readonly PostingEngine $posting,
        private readonly FifoStockService $fifo,
        private readonly TallyOutbox $outbox,
    ) {}

    public function validate(Import $import): Import
    {
        $result = $this->run($import, null, save: false);
        $import->forceFill([
            'status' => 'validated',
            'summary' => array_merge($import->summary ?? [], $result['summary']),
            'errors' => $result['errors'],
        ])->save();

        return $import;
    }

    /** Saves the file. all_or_nothing: one problem and nothing is saved. valid_only: what has a problem is left out. */
    public function commit(Import $import, ?User $user): Import
    {
        if ($import->status === 'committed') {
            throw new DomainException('This import was already committed.', 'IMPORT_ALREADY_COMMITTED');
        }
        $result = $this->run($import, $user, save: true);
        if (! $result['saved']) {
            $import->forceFill(['status' => 'failed', 'errors' => $result['errors']])->save();
            $n = $result['summary']['invalid'];
            throw new DomainException('Some of the file has problems; nothing was imported.', 'IMPORT_HAS_ERRORS', ['file' => ["{$n} with problems."]]);
        }
        $s = $result['summary'];
        $import->forceFill([
            'status' => 'committed',
            'summary' => array_merge($import->summary ?? [], $s, [
                'created' => $s['valid'], 'updated' => 0, 'skipped' => $s['total'] - $s['valid'], 'already_in_books' => $s['existing'],
            ]),
            'errors' => $result['errors'],
        ])->save();

        return $import;
    }

    /** @return array{saved: bool, summary: array<string, mixed>, errors: list<array{row: int, column: string, message: string}>} */
    private function run(Import $import, ?User $user, bool $save): array
    {
        $company = Company::query()->findOrFail($import->company_id);
        if (TallyConnection::query()->where('purpose', TallyConnection::PURPOSE_SYNC)->get()->contains(fn (TallyConnection $c) => $c->isStarted())) {
            throw new DomainException('Tally sync is on for this company, so entries come in by themselves. Disconnect it to import a file.', 'VALIDATION_FAILED', ['file' => ['Tally sync is on.']]);
        }
        set_time_limit(300);
        $path = self::prepare((string) Storage::disk('local')->get($import->file_path));
        $lock = Cache::lock('xml-import:'.$company->id, 300);
        if (! $lock->get()) {
            @unlink($path);
            throw new DomainException('Another XML file is being read for this company. Try again in a minute.', 'VALIDATION_FAILED', ['file' => ['Busy.']]);
        }
        DB::beginTransaction();
        try {
            $result = $this->outbox->applying(fn () => $this->fifo->inBatch(fn () => $this->work($company, $import, $path, $user)));
            $save = $save && ($import->mode !== 'all_or_nothing' || $result['summary']['invalid'] === 0);
            $save ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            @unlink($path);
            $lock->release();
        }

        return ['saved' => $save] + $result;
    }

    /** The upload as packed UTF-8 without the characters XML 1.0 does not allow, for TallyXml::each. */
    private static function prepare(string $bytes): string
    {
        $text = (string) preg_replace('/^\s*<\?xml[^>]*\?>/', '', TallyXmlReader::toUtf8($bytes));
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $text) || ! str_starts_with(ltrim($text), '<')) {
            throw self::invalid();
        }
        $path = tempnam(sys_get_temp_dir(), 'books-xml-');
        if ($path === false || file_put_contents($path, (string) gzencode(TallyXml::clean($text), 1)) === false) {
            throw new \RuntimeException('Cannot write a temporary file.');
        }

        return $path;
    }

    private static function invalid(): DomainException
    {
        return new DomainException('This file could not be read as an XML export of an accounting program.', 'VALIDATION_FAILED', ['file' => ['Not a valid XML export.']]);
    }

    /** @return array{summary: array<string, mixed>, errors: list<array{row: int, column: string, message: string}>} */
    private function work(Company $company, Import $import, string $path, ?User $user): array
    {
        $connection = new TallyConnection(['purpose' => TallyConnection::PURPOSE_FILE]);
        $connection->settings = ['openings' => (bool) ($import->summary['openings'] ?? true)];
        $connection->save();

        [$masters, $entries] = $this->read($path);
        if ($masters === [] && $entries === []) {
            throw new DomainException('No ledgers, items or entries were found in this file.', 'VALIDATION_FAILED', ['file' => ['Nothing to import.']]);
        }
        $rows = $errors = [];
        $names = $this->link($connection, $masters, $entries);
        $newMasters = $this->saveMasters($connection, $names, $rows, $errors);

        // Tally's own kinds are looked up by the entries' type; stock is checked here because a batch does not.
        $applier = new VoucherApplier($this->lenient($company), $user, $names, new VoucherMapper($connection, $company, $names, $this->masters, $this->posting), $this->vouchers);
        foreach ($entries as $e) {
            $rows[] = $row = $this->entry($company, $connection, $names, $applier, $e, $user);
            if ($row['status'] === 'Has problems') {
                $errors[] = ['row' => $row['row'], 'column' => trim($row['kind'].' '.$row['number']), 'message' => $row['notes']];
            }
        }
        $connection->delete();

        $is = fn (string $status) => count(array_filter($rows, fn (array $r) => $r['status'] === $status));
        $kinds = [];
        foreach ($rows as $r) {
            $kinds[$r['kind']] ??= ['kind' => $r['kind'], 'total' => 0, 'ready' => 0, 'existing' => 0, 'problems' => 0, 'left_out' => 0, 'amount' => '0.00'];
            $kinds[$r['kind']]['total']++;
            $kinds[$r['kind']][match ($r['status']) {
                'Ready' => 'ready', 'Already in your books' => 'existing', 'Has problems' => 'problems', default => 'left_out',
            }]++;
            if ($r['status'] === 'Ready' && $r['total'] !== null) {
                $kinds[$r['kind']]['amount'] = Money::str(Money::of($kinds[$r['kind']]['amount'])->plus($r['total']));
            }
        }
        // What needs a look comes first when the list is cut.
        $shown = collect($rows)->sortBy(fn (array $r) => $r['status'] === 'Has problems' ? 0 : 1)->take(self::PREVIEW_ROWS)->sortBy('row')->values()->all();

        return [
            'summary' => [
                'total' => count($rows), 'valid' => $is('Ready'), 'invalid' => $is('Has problems'),
                'existing' => $is('Already in your books'), 'left_out' => $is('Left out'),
                'kinds' => array_values($kinds), 'amount' => Money::str(array_reduce($kinds, fn (BigDecimal $sum, array $k) => $sum->plus($k['amount']), BigDecimal::zero())),
                'new_ledgers' => $newMasters['ledger'], 'new_products' => $newMasters['item'], 'openings_in_file' => $newMasters['openings'],
                'preview' => $shown,
            ],
            'errors' => $errors,
        ];
    }

    /** @return array{0: array<string, array<string, array<string, mixed>>>, 1: list<array<string, mixed>>} masters by kind and name, entries in the order they are saved */
    private function read(string $path): array
    {
        $kindOf = array_flip(MasterReader::TAGS);
        $masters = $entries = [];
        $n = 0;
        foreach (TallyXml::each($path, ['VOUCHER', ...array_keys($kindOf)]) as $el) {
            $tag = $el->getName();
            if ($tag !== 'VOUCHER') {
                $d = MasterReader::read($kindOf[$tag], $el);
                if ($d['name'] !== '') {
                    $masters[$kindOf[$tag]][TallyXml::key($d['name'])] = $d;
                }

                continue;
            }
            if (++$n > self::MAX_ENTRIES) {
                throw new DomainException('Too many entries in one file (max '.self::MAX_ENTRIES.'). Export a shorter period.', 'VALIDATION_FAILED', ['file' => ['Too many entries.']]);
            }
            $v = VoucherReader::read($el);
            $v['type'] = $v['type'] !== '' ? $v['type'] : (string) ($el['VCHTYPE'] ?? '');
            // Places in the file stand for the ids Tally gives, which exports leave out.
            $v['id'] = $n;
            $v['guid'] = 'xml:'.$n;
            $v['stock'] = self::stockLines($el);
            $entries[] = ['row' => $n, 'v' => $v];
        }

        return [$masters, $entries];
    }

    /** Lines of a stock journal. @return list<array{direction: string, name: string, qty: string, unit: ?string, rate: string}> */
    private static function stockLines(SimpleXMLElement $v): array
    {
        $lines = [];
        foreach (['in' => 'INVENTORYENTRIESIN.LIST', 'out' => 'INVENTORYENTRIESOUT.LIST'] as $direction => $tag) {
            foreach ($v->{$tag} as $ie) {
                $name = TallyXml::text($ie, 'STOCKITEMNAME');
                $quantity = TallyXml::quantities(TallyXml::first($ie, 'BILLEDQTY', 'ACTUALQTY'))[0] ?? null;
                if ($name === null || $quantity === null) {
                    continue;
                }
                $amount = Money::of(TallyXml::amount(TallyXml::text($ie, 'AMOUNT')) ?? '0')->abs();
                $qty = Money::of($quantity[0]);
                $rate = $qty->isPositive() && $amount->isPositive() ? (string) $amount->dividedBy($qty, 4, RoundingMode::HalfUp) : (TallyXml::rate(TallyXml::text($ie, 'RATE')) ?? '0');
                $lines[] = ['direction' => $direction, 'name' => $name, 'qty' => $quantity[0], 'unit' => $quantity[1], 'rate' => $rate];
            }
        }

        return $lines;
    }

    /**
     * Stores the names in the file, adds what an export of entries alone leaves out, and puts the entries in order.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $masters
     * @param  list<array<string, mixed>>  $entries
     */
    private function link(TallyConnection $connection, array $masters, array &$entries): TallyNames
    {
        $names = new TallyNames($connection);
        $n = 0;
        $put = function (string $kind, array $d) use ($connection, $names, &$n): void {
            $link = new TallyLink([
                'connection_id' => $connection->id, 'kind' => $kind, 'tally_guid' => $kind.':'.(++$n), 'origin' => TallyLink::FROM_TALLY, 'state' => TallyLink::INCOMING,
                'name' => mb_substr($d['name'], 0, 255), 'type' => mb_substr((string) ($d['parent'] ?? ''), 0, 100) ?: null, 'data' => $d,
            ]);
            $link->save();
            $names->put($link);
        };
        foreach (array_keys(MasterReader::KINDS) as $kind) {
            foreach ($masters[$kind] ?? [] as $d) {
                $put($kind, $d);
            }
        }

        foreach ($entries as &$e) {
            $v = $e['v'];
            $all = TallyGroups::VOUCHER_KINDS + TallyGroups::MEMO_KINDS;
            $kind = $names->kindIn($all, $v['type']);
            if ($kind === null && ($base = self::baseByName($v['type'])) !== null) {
                // "Sales Online" without its voucher type in the file.
                $put(TallyLink::VOUCHER_TYPE, ['name' => $v['type'], 'parent' => $base]);
                $kind = $all[$base];
            }
            if ($kind === 'sales' && $v['optional']) {
                $kind = 'proforma';
            }
            $e['kind'] = $kind;
            foreach ($this->missingMasters($names, $v, $kind) as [$masterKind, $d]) {
                $put($masterKind, $d);
            }
        }
        unset($e);
        usort($entries, fn (array $a, array $b) => [$a['v']['date'], self::RANK[$a['kind']] ?? 4, $a['row']] <=> [$b['v']['date'], self::RANK[$b['kind']] ?? 4, $b['row']]);

        return $names;
    }

    private static function baseByName(string $type): ?string
    {
        foreach (['credit note' => 'Credit Note', 'debit note' => 'Debit Note', 'delivery note|delivery challan' => 'Delivery Note', 'receipt note' => 'Receipt Note', 'stock journal' => 'Stock Journal',
            'sale(?!s? (order|return))' => 'Sales', 'purchase(?! (order|return))' => 'Purchase', 'receipt' => 'Receipt', 'payment' => 'Payment', 'contra' => 'Contra', 'journal' => 'Journal'] as $words => $base) {
            if (preg_match('/\b'.$words.'/i', $type)) {
                return $base;
            }
        }

        return null;
    }

    /**
     * Ledgers and items an entry names that are neither in the file nor here. Only those whose group is certain from the
     * entry itself; any other is reported, so nothing lands in a wrong group.
     *
     * @param  array<string, mixed>  $v
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function missingMasters(TallyNames $names, array $v, ?string $kind): array
    {
        $out = $seen = [];
        $selling = in_array($kind, ['sales', 'credit_note', 'delivery_challan', 'proforma'], true);
        $itemLedgers = array_map(fn ($l) => TallyXml::key((string) $l), array_column($v['items'], 'ledger'));
        $ledgers = array_map(fn (array $e) => [$e['ledger'], $e['party']], $v['entries']);
        if ($v['party'] !== null) {
            $ledgers[] = [$v['party'], true];
        }
        foreach ($ledgers as [$name, $party]) {
            $key = TallyXml::key($name);
            if (isset($seen[$key]) || $names->find(TallyLink::LEDGER, $name) !== null) {
                continue;
            }
            $seen[$key] = true;
            $here = MasterApplier::byName(Ledger::query()->with('group'), $name);
            $head = MasterReader::headIn($name);
            $bill = $selling || in_array($kind, ['purchase', 'debit_note', 'purchase_challan'], true);
            $parent = match (true) {
                $here !== null => $here->group?->name,
                $key === 'cash' => 'Cash-in-Hand',
                $party && $bill => $selling ? 'Sundry Debtors' : 'Sundry Creditors',
                $bill && $head !== null => 'Duties & Taxes',
                in_array($key, $itemLedgers, true) => $selling ? 'Sales Accounts' : 'Purchase Accounts',
                $bill && preg_match('/\bround/i', $name) === 1 => 'Indirect Expenses',
                default => null,
            };
            if ($parent === null) {
                continue;
            }
            $out[] = [TallyLink::LEDGER, [
                'name' => $name, 'parent' => $parent, 'opening' => '0.00', 'bill_wise' => $party, 'gstin' => $party ? $v['gstin'] : null, 'state' => $party ? $v['state'] : null,
                'pincode' => $party ? $v['pincode'] : null, 'mobile' => null, 'email' => null, 'pan' => null, 'address' => $party ? $v['address'] : null,
                'credit_days' => null, 'bank_account_no' => null, 'ifsc' => null, 'tax_head' => $party ? null : $head,
            ]];
        }
        foreach ([...$v['items'], ...$v['stock']] as $item) {
            $key = 'item:'.TallyXml::key($item['name']);
            if (isset($seen[$key]) || $names->find(TallyLink::ITEM, $item['name']) !== null) {
                continue;
            }
            $seen[$key] = true;
            $hsn = $item['hsn'] ?? null;
            $out[] = [TallyLink::ITEM, [
                'name' => $item['name'], 'parent' => null, 'unit' => $item['unit'] ?? $item['quantities'][0][1] ?? null, 'service' => $hsn !== null && str_starts_with($hsn, '99'),
                'hsn' => $hsn, 'gst_rate' => $item['gst_rate'] ?? null, 'opening_qty' => '0', 'opening_rate' => '0',
            ]];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{row: int, column: string, message: string}>  $errors
     * @return array{ledger: list<string>, item: list<string>, openings: int}
     */
    private function saveMasters(TallyConnection $connection, TallyNames $names, array &$rows, array &$errors): array
    {
        $last = ['ledger' => (int) Ledger::withTrashed()->max('id'), 'item' => (int) Product::withTrashed()->max('id')];
        $new = ['ledger' => [], 'item' => [], 'openings' => 0];
        foreach ($connection->links()->where('kind', TallyLink::GROUP)->orderBy('id')->get() as $group) {
            if (TallyGroups::systemKey((string) $group->name) === null) {
                $this->masters->groupId($names, $group->name);
            }
        }
        foreach ([TallyLink::LEDGER, TallyLink::ITEM] as $kind) {
            foreach ($connection->links()->where('kind', $kind)->orderBy('id')->get() as $link) {
                $d = (array) $link->data;
                $label = $kind === TallyLink::LEDGER ? 'Ledger' : 'Item';
                $status = 'Ready';
                $note = '';
                try {
                    DB::transaction(function () use ($connection, $names, $link, $d, $kind): void {
                        $this->masters->apply($connection, $names, $link);
                        if ($kind === TallyLink::ITEM && ($d['parent'] ?? null) !== null) {
                            $this->categorise((int) $link->record_id, $d['parent']);
                        }
                    });
                    if ($link->record_id > $last[$kind]) {
                        $new[$kind][] = (string) $link->name;
                    } else {
                        $status = 'Already in your books';
                    }
                    if ($connection->setting('openings') && ! Money::of($d['opening'] ?? $d['opening_qty'] ?? '0')->isZero()) {
                        $new['openings']++;
                    }
                } catch (DomainException $e) {
                    [$status, $note] = ['Has problems', $e->getMessage()];
                    $errors[] = ['row' => 0, 'column' => $label.' '.$link->name, 'message' => $note];
                }
                $rows[] = self::row(0, $label, (string) $link->name, null, (string) ($d['parent'] ?? ''), null, $status, $note);
            }
        }

        return $new;
    }

    private function categorise(int $productId, string $category): void
    {
        $product = Product::query()->findOrFail($productId);
        if ($product->category_id === null) {
            $product->category_id = ProductCategory::query()->firstOrCreate(['name' => mb_substr($category, 0, 100)])->id;
            $product->save();
        }
    }

    /**
     * @param  array{row: int, v: array<string, mixed>, kind: ?string}  $e
     * @return array<string, mixed> preview row
     */
    private function entry(Company $company, TallyConnection $connection, TallyNames $names, VoucherApplier $applier, array $e, ?User $user): array
    {
        $v = $e['v'];
        $type = VoucherType::tryFrom((string) $e['kind']);
        $row = fn (string $status, string $note = '', ?string $total = null) => self::row($e['row'], $type?->label() ?? ($v['type'] !== '' ? $v['type'] : 'Entry'), $v['number'], $v['date'], (string) ($v['buyer'] ?? $v['party'] ?? ''),
            $total ?? (string) Money::round2(VoucherApplier::total($v)), $status, $note);
        if ($e['kind'] === null) {
            return $row('Left out', "Aristo does not keep {$v['type']} entries.");
        }
        if ($v['date'] === null) {
            return $row('Has problems', 'The entry has no date.');
        }
        if (VoucherXml::voucherId($v['remote_id'], $company->id) !== null && Voucher::query()->whereKey(VoucherXml::voucherId($v['remote_id'], $company->id))->exists()) {
            return $row('Already in your books');
        }
        $last = (int) Voucher::query()->max('id');
        try {
            return DB::transaction(function () use ($company, $connection, $names, $applier, $user, $v, $type, $row, $last): array {
                if ($type !== null && $type->isMemo()) {
                    if ($v['cancelled']) {
                        return $row('Left out', 'Cancelled in the file.');
                    }
                    $voucher = $this->memo($company, $names, $type, $v, $user);
                    if ($voucher === null) {
                        return $row('Already in your books');
                    }
                } else {
                    $link = new TallyLink([
                        'connection_id' => $connection->id, 'kind' => TallyLink::VOUCHER, 'tally_guid' => $v['guid'], 'tally_id' => $v['id'], 'origin' => TallyLink::FROM_TALLY,
                        'state' => TallyLink::INCOMING, 'name' => mb_substr($v['number'], 0, 255), 'data' => $v,
                    ]);
                    $link->save();
                    $applier->apply($link);
                    if ($link->state === TallyLink::SKIPPED) {
                        return $row('Left out', str_replace('in Tally', 'in the file', (string) $link->message));
                    }
                    if ($link->state !== TallyLink::SYNCED) {
                        return $row('Has problems', $link->reason === 'same_number' ? 'Another entry here has this number: '.preg_replace('/^Aristo already has (.*?)\. In Tally .*$/u', '$1', (string) $link->message).'.' : 'Debit and credit of this entry do not match in the file.');
                    }
                    if ($link->record_id <= $last) {
                        return $row('Already in your books');
                    }
                    $voucher = Voucher::query()->findOrFail($link->record_id);
                }
                if (! $company->setting('allow_negative_stock')) {
                    $this->checkStock($voucher);
                }
                $total = Money::str($voucher->grand_total);
                $notes = array_filter([
                    $voucher->voucher_number !== $v['number'] && $v['number'] !== '' ? "Saved as {$voucher->voucher_number}, because the number is used twice or belongs to another kind of entry." : null,
                    $type === null ? 'Saved as a journal.' : null,
                    str_replace('in Tally', 'in the file', (string) BillCheck::problem($voucher)),
                ]);

                return $row('Ready', implode(' ', $notes), $total);
            });
        } catch (DomainException $e2) {
            return $row('Has problems', $e2->errorCode === 'LEDGER_MISSING' || $e2->errorCode === 'ITEM_MISSING'
                ? str_replace('has not come from Tally yet', 'is not in this file or in your books. Export the masters too', $e2->getMessage()) : $e2->getMessage());
        }
    }

    /** Challans, proformas and stock vouchers. Null when the number is already in the books. @param array<string, mixed> $v */
    private function memo(Company $company, TallyNames $names, VoucherType $type, array $v, ?User $user): ?Voucher
    {
        $number = mb_substr($v['number'] !== '' ? $v['number'] : 'X'.$v['id'], 0, 40);
        $fy = $this->vouchers->financialYearFor($company, $v['date']);
        if (VoucherNumberService::used($fy, $type, $number)) {
            return null;
        }
        $product = fn (string $name): int => $names->recordId(TallyLink::ITEM, $name) ?? throw new DomainException("Item \"{$name}\" has not come from Tally yet.", 'ITEM_MISSING');
        if ($type === VoucherType::StockJournal) {
            $in = new VoucherInput(type: $type, date: $v['date'],
                items: array_map(fn (array $l) => new ItemInput(productId: $product($l['name']), qty: $l['qty'], rate: $l['rate'], drCr: $l['direction'] === 'in' ? 'dr' : 'cr'), $v['stock']),
                reason: $v['narration'] !== null ? mb_substr($v['narration'], 0, 255) : 'From an XML file', voucherNumber: $number, importedNumber: true);

            return $this->vouchers->create($company, $in, $user);
        }

        $party = $names->ledger($v['party']) ?? throw new DomainException('The entry has no party.', 'VALIDATION_FAILED');
        $items = [];
        foreach ($v['items'] as $item) {
            $qty = Money::of($item['quantities'][0][0] ?? '0');
            $amount = Money::of($item['amount'])->abs();
            $items[] = new ItemInput(
                productId: $product($item['name']), description: $item['description'] !== null ? mb_substr($item['description'], 0, 255) : null, qty: (string) $qty,
                rate: $item['rate'] !== null ? ltrim($item['rate'], '-') : ($qty->isPositive() ? (string) $amount->dividedBy($qty, 4, RoundingMode::HalfUp) : '0'),
                discountPct: $item['discount'], gstRate: $item['gst_rate'] !== null ? Money::str($item['gst_rate']) : null,
                hsnSac: $item['hsn'] !== null && strlen($item['hsn']) <= 8 ? $item['hsn'] : null, taxable: $amount->isPositive() ? Money::str($amount) : null,
            );
        }
        $state = TallyXml::state($v['place_of_supply']) ?? TallyXml::state($v['state']);
        $in = new VoucherInput(type: $type, date: $v['date'], items: $items, partyLedgerId: $party->system_key === 'cash' ? null : $party->id,
            referenceNo: $v['reference'] !== null ? mb_substr($v['reference'], 0, 50) : null, referenceDate: $v['reference_date'], placeOfSupplyStateId: $state?->id,
            narration: $v['narration'] !== null ? mb_substr($v['narration'], 0, 1000) : null, billingName: $v['buyer'] !== null ? mb_substr($v['buyer'], 0, 150) : null,
            billingAddress: $v['address'] !== null ? mb_substr($v['address'], 0, 500) : null, voucherNumber: $number, importedNumber: true);

        return $this->vouchers->create($company, $in, $user);
    }

    /** With negative stock off, an entry may not take any item below zero on any day. */
    private function checkStock(Voucher $voucher): void
    {
        $out = StockMovement::query()->where('voucher_id', $voucher->id)->where('direction', 'out')->distinct()->pluck('product_id');
        foreach ($out as $productId) {
            $running = StockMovement::query()->where('product_id', $productId)
                ->selectRaw("SUM(CASE WHEN direction = 'in' THEN qty ELSE -qty END) OVER (ORDER BY date, CASE WHEN direction = 'in' THEN 0 ELSE 1 END, id) AS have");
            if (DB::query()->fromSub($running, 't')->where('have', '<', 0)->doesntExist()) {
                continue;
            }
            $have = BigDecimal::zero();
            foreach (StockMovement::query()->where('product_id', $productId)->orderBy('date')->orderByRaw("CASE WHEN direction = 'in' THEN 0 ELSE 1 END")->orderBy('id')->toBase()->get(['direction', 'qty']) as $m) {
                $before = $have;
                $have = $m->direction === 'in' ? $have->plus($m->qty) : $have->minus($m->qty);
                if ($have->isNegative()) {
                    throw DomainException::insufficientStock((string) Product::query()->whereKey($productId)->value('name'), (string) Money::round3($before));
                }
            }
        }
    }

    /** Lets VoucherService queue the stock values; checkStock() keeps the company's own rule. */
    private function lenient(Company $company): Company
    {
        $copy = clone $company;
        $copy->settings = array_merge($copy->settings ?? [], ['allow_negative_stock' => true]);

        return $copy;
    }

    /** @return array<string, mixed> */
    private static function row(int $row, string $kind, string $number, ?string $date, string $party, ?string $total, string $status, string $note): array
    {
        return [
            'row' => $row, 'kind' => $kind, 'number' => $number, 'date' => $date !== null ? date('d-m-Y', (int) strtotime($date)) : null,
            'party' => $party, 'total' => $total, 'status' => $status, 'notes' => $note,
        ];
    }
}
