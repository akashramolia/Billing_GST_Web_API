<?php

declare(strict_types=1);

namespace App\Domain\Export;

use App\Domain\TallySync\TallyNames;
use App\Domain\TallySync\VoucherXml;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\TallyConnection;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Masters and entries of any kind as one XML file in Tally's import layout (module 20, T-272). Entries are written by the
 * same code as the Tally sync, so each balances as in our books. The masters the entries need always come along.
 * UTF-16 LE with BOM and CRLF, like Tally's own export. Cancelled entries are left out.
 */
final class BooksXml
{
    /** Our type => the voucher type in the file when the user keeps the usual ones. */
    private const USUAL = [
        'sales' => 'Sales', 'purchase' => 'Purchase', 'receipt' => 'Receipt', 'payment' => 'Payment', 'journal' => 'Journal',
        'credit_note' => 'Credit Note', 'debit_note' => 'Debit Note', 'delivery_challan' => 'Delivery Note', 'proforma' => 'Sales',
        'purchase_challan' => 'Receipt Note', 'stock_journal' => 'Stock Journal', 'gst_expense' => 'Purchase', 'asset_purchase' => 'Purchase',
    ];

    public function __construct(private readonly CurrentCompany $current) {}

    /**
     * Writes the file and returns its path; the caller deletes it.
     *
     * @param  list<VoucherType>  $types
     * @param  bool  $masters  every master, not only those the entries use
     * @param  bool  $openings  with opening balances and opening stock (only with $masters)
     * @param  bool  $ownTypes  voucher types "Aristo Sales" … numbered by hand, so the other program keeps our numbers
     */
    public function write(Company $company, CarbonImmutable $from, CarbonImmutable $to, array $types, bool $masters, bool $openings, bool $ownTypes): string
    {
        return $this->current->runAs($company, function () use ($company, $from, $to, $types, $masters, $openings, $ownTypes): string {
            // A connection that is never saved: nothing is linked, so every master is written under our own name.
            $connection = new TallyConnection;
            $connection->settings = $ownTypes ? [] : ['types' => self::USUAL];
            $xml = new VoucherXml($connection, $company, new TallyNames($connection), app(TallyMasters::class));
            $xml->startFile();
            if ($masters) {
                $xml->allMasters($openings);
            }

            // Which masters the entries need is known only after writing them, but the masters must come first.
            $entries = tmpfile();
            $path = tempnam(sys_get_temp_dir(), 'books-xml-');
            $out = $path !== false ? fopen($path, 'wb') : false;
            if ($entries === false || $path === false || $out === false) {
                throw new \RuntimeException('Cannot write a temporary file.');
            }
            try {
                foreach ($this->query($from, $to, $types)->with(['items.product.unit', 'items.unit', 'entries', 'placeOfSupply', 'party.state', 'cashBankLedger'])
                    ->orderBy('date')->orderBy('id')->lazy(200) as $voucher) {
                    fwrite($entries, self::encode($xml->one($voucher)."\n"));
                }
                fwrite($out, "\xFF\xFE".self::encode("<ENVELOPE>\n<HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER>\n<BODY>\n<IMPORTDATA>\n<REQUESTDESC><REPORTNAME>All Masters</REPORTNAME></REQUESTDESC>\n<REQUESTDATA>\n"));
                fwrite($out, self::encode($xml->mastersSoFar()."\n"));
                rewind($entries);
                stream_copy_to_stream($entries, $out);
                fwrite($out, self::encode("</REQUESTDATA>\n</IMPORTDATA>\n</BODY>\n</ENVELOPE>\n"));
            } finally {
                fclose($entries);
                fclose($out);
            }

            return $path;
        });
    }

    /**
     * @param  list<VoucherType>  $types
     * @return Builder<Voucher>
     */
    public function query(CarbonImmutable $from, CarbonImmutable $to, array $types): Builder
    {
        return Voucher::query()->posted()->whereIn('voucher_type', array_map(fn (VoucherType $t) => $t->value, $types))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()]);
    }

    private static function encode(string $utf8): string
    {
        return mb_convert_encoding(str_replace(["\r\n", "\n", '</TALLYMESSAGE><TALLYMESSAGE'], ["\n", "\r\n", "</TALLYMESSAGE>\r\n<TALLYMESSAGE"], $utf8), 'UTF-16LE', 'UTF-8');
    }
}
