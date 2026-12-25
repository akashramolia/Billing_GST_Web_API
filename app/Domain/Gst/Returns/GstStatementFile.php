<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Domain\Exceptions\DomainException;
use App\Models\Company;
use App\Models\GstStatement;
use App\Models\GstStatementLine;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Reads the JSON of GSTR-2A or GSTR-2B from the GST portal (module 27). A new file for the same month replaces the
 * earlier one, because suppliers keep filing. Imports of goods and ISD credit are not read.
 */
final class GstStatementFile
{
    private const BAD = 'This is not a GSTR-2A or GSTR-2B file. On the GST portal choose the month, then "Download JSON file".';

    /** @param string|null $month "2026-12", used when the file does not name its month */
    public function store(Company $company, string $kind, string $json, string $fileName, ?string $month = null, ?User $user = null): GstStatement
    {
        // Amounts stay as written: a number in the file must not pass through a float.
        $json = preg_replace(['/^\xEF\xBB\xBF/', '/"(?:\\\\.|[^"\\\\])*+"(*SKIP)(*FAIL)|-?\d+\.\d+(?:[eE][+-]?\d+)?/'], ['', '"$0"'], $json) ?? '';
        $root = json_decode($json, true, 64);
        if (! is_array($root)) {
            throw new DomainException(self::BAD, 'NOT_A_GST_FILE');
        }
        while (isset($root['data']) && is_array($root['data'])) {
            $root = $root['data'];
        }
        $docs = isset($root['docdata']) && is_array($root['docdata']) ? $root['docdata'] : $root;
        $is2b = isset($root['docdata']) || isset($root['itcsumm']) || isset($root['rtnprd']);
        if (! $is2b && ! array_filter(['b2b', 'b2ba', 'cdn', 'cdna', 'cdnr'], fn (string $k): bool => isset($docs[$k]))) {
            throw new DomainException(self::BAD, 'NOT_A_GST_FILE');
        }
        if ($is2b !== ($kind === '2b')) {
            throw new DomainException('This file is '.($is2b ? 'GSTR-2B' : 'GSTR-2A').'. Open the '.($is2b ? 'GSTR-2B' : 'GSTR-2A').' page to upload it.', 'OTHER_GST_FILE');
        }
        $gstin = strtoupper((string) ($root['gstin'] ?? ''));
        if ($gstin !== '' && $gstin !== strtoupper((string) $company->gstin)) {
            throw new DomainException('This file is of GSTIN '.$gstin.', but the GSTIN of '.$company->name.' is '.($company->gstin ?: 'empty').'.', 'OTHER_GSTIN');
        }
        $period = (string) ($root['rtnprd'] ?? $root['fp'] ?? $root['ret_period'] ?? '');
        if (preg_match('/^(0[1-9]|1[0-2])(\d{4})$/', $period, $m) === 1) {
            $month = $m[2].'-'.$m[1];
        }
        if ($month === null || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new DomainException('Choose the month of this file.', 'GST_MONTH_MISSING');
        }

        $lines = $this->lines($docs);

        return DB::transaction(function () use ($kind, $month, $fileName, $user, $lines): GstStatement {
            GstStatement::query()->where('kind', $kind)->where('month', $month)->delete();
            $statement = GstStatement::query()->create(['kind' => $kind, 'month' => $month, 'file_name' => mb_substr($fileName, 0, 255), 'user_id' => $user?->id]);
            foreach (array_chunk($lines, 500) as $chunk) {
                GstStatementLine::query()->insert(array_map(fn (array $l): array => ['statement_id' => $statement->id] + $l, $chunk));
            }

            return $statement;
        });
    }

    /**
     * @param  array<string, mixed>  $docs
     * @return list<array<string, mixed>>
     */
    private function lines(array $docs): array
    {
        $out = [];
        foreach (['b2b' => 'inv', 'b2ba' => 'inv', 'cdnr' => 'nt', 'cdnra' => 'nt', 'cdn' => 'nt', 'cdna' => 'nt'] as $section => $list) {
            foreach (self::list($docs[$section] ?? null) as $supplier) {
                $gstin = strtoupper(trim((string) ($supplier['ctin'] ?? '')));
                if (strlen($gstin) !== 15) {
                    continue;
                }
                foreach (self::list($supplier[$list] ?? null) as $d) {
                    $no = trim((string) ($d['inum'] ?? $d['ntnum'] ?? $d['nt_num'] ?? ''));
                    if ($no === '') {
                        continue;
                    }
                    $tax = $this->tax($d);
                    $type = $list === 'inv' ? GstStatementLine::INVOICE
                        : (strtoupper((string) ($d['ntty'] ?? $d['typ'] ?? 'C')) === 'D' ? GstStatementLine::DEBIT : GstStatementLine::CREDIT);
                    // An amended document takes the place of the first one.
                    $key = $gstin.'|'.$type.'|'.mb_strtoupper((string) ($d['oinum'] ?? $d['ontnum'] ?? $d['ont_num'] ?? $no));
                    $out[$key] = [
                        'supplier_gstin' => $gstin, 'supplier_name' => isset($supplier['trdnm']) ? mb_substr((string) $supplier['trdnm'], 0, 255) : null,
                        'doc_type' => $type, 'doc_no' => mb_substr($no, 0, 40), 'doc_date' => self::date((string) ($d['dt'] ?? $d['idt'] ?? $d['nt_dt'] ?? '')),
                        'value' => Money::str(self::amount($d['val'] ?? null)),
                        ...array_map(fn (BigDecimal $v): string => Money::str($v), $tax),
                        'reverse_charge' => strtoupper((string) ($d['rev'] ?? $d['rchrg'] ?? 'N')) === 'Y',
                        'itc_available' => strtoupper((string) ($d['itcavl'] ?? 'Y')) !== 'N',
                    ];
                }
            }
        }

        return array_values($out);
    }

    /** GSTR-2B gives the tax of the whole document, GSTR-2A per rate. @param array<string, mixed> $d @return array{taxable: BigDecimal, igst: BigDecimal, cgst: BigDecimal, sgst: BigDecimal, cess: BigDecimal} */
    private function tax(array $d): array
    {
        $rows = isset($d['txval']) ? [$d] : self::list($d['itms'] ?? $d['items'] ?? null);
        $sum = fn (string ...$keys): BigDecimal => Money::sum(array_map(function (array $r) use ($keys): string {
            $r = isset($r['itm_det']) && is_array($r['itm_det']) ? $r['itm_det'] : $r;
            foreach ($keys as $k) {
                if (isset($r[$k])) {
                    return self::amount($r[$k]);
                }
            }

            return '0';
        }, $rows));

        return ['taxable' => $sum('txval'), 'igst' => $sum('igst', 'iamt'), 'cgst' => $sum('cgst', 'camt'), 'sgst' => $sum('sgst', 'samt'), 'cess' => $sum('cess', 'csamt')];
    }

    private static function amount(mixed $v): string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';

        return is_numeric($v) ? $v : '0';
    }

    private static function date(string $d): ?string
    {
        return preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', trim($d), $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? "{$m[3]}-{$m[2]}-{$m[1]}" : null;
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, is_array(...))) : [];
    }
}
