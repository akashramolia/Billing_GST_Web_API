<?php

declare(strict_types=1);

/*
 * A simulated Tally on a port, for trying the connector without Tally:
 *   FAKE_TALLY_STATE=/tmp/tally.bin php -S 127.0.0.1:9000 tests/Support/fake-tally-server.php
 * It answers like Tally is documented to. Passing here does not prove that a real Tally accepts the same.
 */

require __DIR__.'/../../vendor/autoload.php';

use App\Domain\TallySync\MasterReader;
use Tests\Support\FakeTally;

$file = getenv('FAKE_TALLY_STATE') ?: sys_get_temp_dir().'/fake-tally.bin';
$tally = is_file($file) ? unserialize((string) file_get_contents($file), ['allowed_classes' => [FakeTally::class]]) : new FakeTally;
$raw = (string) file_get_contents('php://input');
$text = str_starts_with($raw, "\xFF\xFE") ? (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE') : $raw;
$has = fn (string $pattern): ?array => preg_match($pattern, $text, $m) === 1 ? $m : null;
$date = fn (?array $m): ?string => $m === null ? null : date('Y-m-d', (int) strtotime($m[1]));

if ($has('~<TYPE>Company</TYPE>~')) {
    $answer = '<ENVELOPE><BODY><DATA><COLLECTION><COMPANY NAME="Mahavir Traders 2026-27"><GUID TYPE="String">'.FakeTally::GUID.'</GUID></COMPANY></COLLECTION></DATA></BODY></ENVELOPE>';
} elseif ($m = $has('~</FETCH>|<TYPE>(Voucher|Ledger|Group|StockItem|Unit|VoucherType)</TYPE>~')) {
    $object = $has('~<TYPE>(Voucher|Ledger|Group|StockItem|Unit|VoucherType)</TYPE>~')[1];
    $kinds = ['Voucher' => 'voucher'] + array_combine(array_column(MasterReader::KINDS, 0), array_keys(MasterReader::KINDS));
    preg_match_all('~\$MasterID = (\d+)~', $text, $ids);
    $answer = $tally->export(array_filter([
        'kind' => $kinds[$object], 'from' => $date($has('~<SVFROMDATE[^>]*>([^<]+)~')), 'to' => $date($has('~<SVTODATE[^>]*>([^<]+)~')),
        'after_alter_id' => (int) ($has('~\$AlterID &gt; (\d+)~')[1] ?? 0), 'ids' => $ids[1] !== [] ? array_map('intval', $ids[1]) : null,
    ], fn ($v) => $v !== null));
} elseif ($m = $has('~<REPORTNAME>(All Masters|Vouchers)</REPORTNAME>.*<REQUESTDATA>(.*)</REQUESTDATA>~s')) {
    $r = $tally->import([['kind' => $m[1] === 'Vouchers' ? 'voucher' : 'masters', 'xml' => $m[2]]])[0] + ['last_voucher_id' => 0, 'altered' => 0, 'cancelled' => 0];
    $answer = "<ENVELOPE><BODY><DATA><IMPORTRESULT><CREATED>{$r['created']}</CREATED><ALTERED>{$r['altered']}</ALTERED><DELETED>0</DELETED><LASTVCHID>{$r['last_voucher_id']}</LASTVCHID><LASTMID>0</LASTMID>"
        ."<COMBINED>0</COMBINED><IGNORED>0</IGNORED><ERRORS>{$r['errors']}</ERRORS><CANCELLED>{$r['cancelled']}</CANCELLED></IMPORTRESULT>"
        .implode('', array_map(fn ($e) => '<LINEERROR>'.htmlspecialchars($e, ENT_XML1).'</LINEERROR>', $r['line_errors'])).'</DATA></BODY></ENVELOPE>';
    file_put_contents($file, serialize($tally));
} else {
    $answer = '<RESPONSE>Unknown Request, cannot be processed</RESPONSE>';
}
header('Content-Type: text/xml; charset=utf-16');
echo mb_convert_encoding($answer, 'UTF-16LE', 'UTF-8');
