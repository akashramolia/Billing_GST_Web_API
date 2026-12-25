<?php

declare(strict_types=1);

namespace App\Actions\Export;

use App\Domain\Export\BooksXml;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Masters and entries of the chosen kinds as an XML file (module 20, T-272), shared by the API and the web panel. */
final class BooksXmlExportActions
{
    public const MAX_DAYS = 400;

    public function __construct(private readonly BooksXml $xml, private readonly CurrentCompany $current) {}

    /**
     * @param  array<string, mixed>  $input  from, to, types (voucher types; none = masters only), masters, openings, own_types
     *
     * @throws ValidationException
     */
    public function download(Company $company, ?User $user, array $input): StreamedResponse
    {
        $data = Validator::make($input, [
            'types' => ['nullable', 'array'],
            'types.*' => ['string', Rule::enum(VoucherType::class)],
            'from' => ['required_with:types', 'nullable', 'date'],
            'to' => ['required_with:types', 'nullable', 'date', 'after_or_equal:from'],
            'masters' => ['nullable', 'boolean'],
            'openings' => ['nullable', 'boolean'],
            'own_types' => ['nullable', 'boolean'],
        ])->validate();
        $types = array_values(array_map(fn (string $t) => VoucherType::from($t), $data['types'] ?? []));
        $masters = (bool) ($data['masters'] ?? false);
        if ($types === [] && ! $masters) {
            throw ValidationException::withMessages(['types' => 'Choose what to export.']);
        }
        $from = CarbonImmutable::parse($data['from'] ?? 'today')->startOfDay();
        $to = CarbonImmutable::parse($data['to'] ?? 'today')->startOfDay();
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Pick at most one financial year at a time.']);
        }
        if (! $masters && $this->current->runAs($company, fn () => $this->xml->query($from, $to, $types)->doesntExist())) {
            throw ValidationException::withMessages(['from' => 'No entries of this kind between '.$from->format('d-m-Y').' and '.$to->format('d-m-Y').'.']);
        }

        set_time_limit(300);
        $path = $this->xml->write($company, $from, $to, $types, $masters, $masters && (bool) ($data['openings'] ?? false), (bool) ($data['own_types'] ?? false));
        activity()->performedOn($company)->causedBy($user)
            ->withProperties(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'types' => array_map(fn (VoucherType $t) => $t->value, $types), 'masters' => $masters])
            ->log('books exported as XML');

        return response()->streamDownload(function () use ($path): void {
            try {
                readfile($path);
            } finally {
                @unlink($path);
            }
        }, self::fileName($company, $types === [], $from, $to), ['Content-Type' => 'application/xml; charset=UTF-16LE']);
    }

    private static function fileName(Company $company, bool $mastersOnly, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $company->name), '-') ?: 'Company';

        return $mastersOnly ? "Masters-XML-{$name}.xml" : "Books-XML-{$name}-{$from->format('Y-m-d')}-to-{$to->format('Y-m-d')}.xml";
    }
}
