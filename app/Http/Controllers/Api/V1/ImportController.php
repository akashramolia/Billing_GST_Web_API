<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Backup\RestoreActions;
use App\Domain\Import\BooksXmlImporter;
use App\Domain\Import\FlipkartImporter;
use App\Domain\Import\MasterImporter;
use App\Domain\Import\MeeshoImporter;
use App\Domain\Import\OnlineSalesImporter;
use App\Domain\Import\SalesXmlImporter;
use App\Exports\ImportTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\Import;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Excel import of masters, XML import of sales bills or of everything in the file (module 21), and Meesho / Flipkart sales (module 31). */
final class ImportController extends Controller
{
    public function __construct(private readonly MasterImporter $importer, private readonly SalesXmlImporter $sales, private readonly BooksXmlImporter $books, private readonly MeeshoImporter $meesho, private readonly FlipkartImporter $flipkart) {}

    public function template(string $type): BinaryFileResponse
    {
        abort_unless(in_array($type, MasterImporter::TYPES, true), 404);

        return Excel::download(new ImportTemplateExport(array_keys(MasterImporter::columns($type)), MasterImporter::sample($type)), $type.'-template.xlsx');
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $xml = in_array($request->input('type'), [SalesXmlImporter::TYPE, BooksXmlImporter::TYPE], true);
        if ($online = $this->online((string) $request->string('type'))) {
            return $this->storeOnlineSales($request, $company, $online);
        }
        $data = $request->validate([
            'type' => ['required', Rule::in([...MasterImporter::TYPES, SalesXmlImporter::TYPE, BooksXmlImporter::TYPE])],
            // XML exports are UTF-16 text, so check the extension, not the sniffed type.
            'file' => ['required', 'file', $xml ? 'extensions:xml' : 'mimes:xlsx', 'max:'.config('billing.import_max_kb')],
            'mode' => ['nullable', Rule::in(['valid_only', 'all_or_nothing'])],
            'on_existing' => ['nullable', Rule::in(['skip', 'update'])],
            'openings' => ['nullable', 'boolean'],
        ]);
        $path = $request->file('file')->storeAs('imports/'.$company->id, bin2hex(random_bytes(12)).($xml ? '.xml' : '.xlsx'), 'local');

        $import = Import::query()->create([
            'user_id' => $request->user()->id,
            'type' => $data['type'],
            'file_path' => $path,
            'mode' => $data['mode'] ?? 'valid_only',
            'status' => 'pending',
            'summary' => $data['type'] === BooksXmlImporter::TYPE ? ['openings' => (bool) ($data['openings'] ?? true)] : ['on_existing' => $data['on_existing'] ?? 'skip'],
        ]);

        return ApiResponse::data($this->present(match ($data['type']) {
            BooksXmlImporter::TYPE => $this->books->validate($import),
            SalesXmlImporter::TYPE => $this->sales->validate($import),
            default => $this->importer->validate($import),
        }), status: 201);
    }

    private function online(string $type): ?OnlineSalesImporter
    {
        return match ($type) {
            MeeshoImporter::TYPE => $this->meesho,
            FlipkartImporter::TYPE => $this->flipkart,
            default => null,
        };
    }

    private function storeOnlineSales(Request $request, Company $company, OnlineSalesImporter $importer): JsonResponse
    {
        $file = ['file', 'mimes:xlsx', 'max:'.config('billing.import_max_kb')];
        $data = $request->validate([
            'file' => ['required', ...$file],
            'returns_file' => $importer instanceof MeeshoImporter ? ['nullable', ...$file] : ['prohibited'], // Flipkart has both in one file
            'month' => ['required', 'date_format:Y-m'],
            'reduce_stock' => ['nullable', 'boolean'],
        ]);
        $path = $request->file('file')->storeAs('imports/'.$company->id, bin2hex(random_bytes(12)).'.xlsx', 'local');
        $returns = $request->file('returns_file');
        $returns?->storeAs(dirname((string) $path), basename(MeeshoImporter::returnsPath((string) $path)), 'local');
        $import = $importer->start((string) $path, $data['month'], (bool) ($data['reduce_stock'] ?? false), $request->user(), $returns !== null);

        return ApiResponse::data($this->present($importer->validate($import)), status: 201);
    }

    public function show(Company $company, Import $import): JsonResponse
    {
        abort_if($import->type === RestoreActions::TYPE, 404); // has its own routes

        return ApiResponse::data($this->present($import));
    }

    public function commit(Request $request, Company $company, Import $import): JsonResponse
    {
        abort_if($import->type === RestoreActions::TYPE, 404);
        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['valid_only', 'all_or_nothing'])],
            'on_existing' => ['nullable', Rule::in(['skip', 'update'])],
        ]);
        if ($online = $this->online($import->type)) {
            return ApiResponse::data($this->present($online->commit($import, $request->user())));
        }
        // The app sends the choices on screen when Import is pressed; they win over the upload's.
        MasterImporter::applyChoices($import, $data['mode'] ?? null, $data['on_existing'] ?? null);

        return ApiResponse::data($this->present(match ($import->type) {
            BooksXmlImporter::TYPE => $this->books->commit($import, $request->user()),
            SalesXmlImporter::TYPE => $this->sales->commit($import, $request->user()),
            default => $this->importer->commit($import),
        }));
    }

    /** @return array<string, mixed> */
    private function present(Import $import): array
    {
        return [
            'id' => $import->id,
            'type' => $import->type,
            'mode' => $import->mode,
            'status' => $import->status,
            'summary' => $import->summary,
            'errors' => $import->errors ?? [],
            'created_at' => $import->created_at?->toIso8601String(),
        ];
    }
}
