<?php

declare(strict_types=1);

namespace App\Actions\Export;

use App\Domain\Export\TallySalesXml;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sales invoices as a Tally import XML file (module 20), shared by the API and the web panel. */
final class TallySalesExportActions
{
    public const MAX_DAYS = 400;

    public function __construct(private readonly TallySalesXml $xml) {}

    /**
     * @param  array<string, mixed>  $input  from, to (dates), voucher_type (Tally voucher type name, default "Sales")
     *
     * @throws ValidationException
     */
    public function download(Company $company, ?User $user, array $input): StreamedResponse
    {
        $data = Validator::make($input, [
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'voucher_type' => ['nullable', 'string', 'max:50'],
        ])->validate();
        $from = CarbonImmutable::parse($data['from'])->startOfDay();
        $to = CarbonImmutable::parse($data['to'])->startOfDay();
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Pick at most one financial year at a time.']);
        }
        if ($this->xml->vouchers($company, $from, $to)->isEmpty()) {
            throw ValidationException::withMessages(['from' => 'No sales invoices between '.$from->format('d-m-Y').' and '.$to->format('d-m-Y').'.']);
        }
        $type = trim((string) ($data['voucher_type'] ?? '')) ?: 'Sales';

        $bytes = $this->xml->file($company, $from, $to, $type);
        activity()->performedOn($company)->causedBy($user)
            ->withProperties(['from' => $from->toDateString(), 'to' => $to->toDateString()])
            ->log('sales exported to Tally XML');

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $this->xml->fileName($company, $from, $to), ['Content-Type' => 'application/xml; charset=UTF-16LE']);
    }
}
