<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Export\BooksXmlExportActions;
use App\Actions\Export\ExcelExportActions;
use App\Actions\Export\TallySalesExportActions;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Data files of the books (module 20): XML in Tally's import layout, sales alone or everything, and Excel. */
final class TallyExportController extends Controller
{
    public function sales(Request $request, Company $company, TallySalesExportActions $actions): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $actions->download($company, $user, $request->only(['from', 'to', 'voucher_type']));
    }

    /** GET /companies/{c}/exports/excel?sheets[]&from&to */
    public function excel(Request $request, Company $company, ExcelExportActions $actions): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $actions->download($company, $user, $request->only(['sheets', 'from', 'to']));
    }

    /** GET /companies/{c}/exports/books-xml?from&to&types[]&masters&openings&own_types */
    public function books(Request $request, Company $company, BooksXmlExportActions $actions): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $actions->download($company, $user, $request->only(['from', 'to', 'types', 'masters', 'openings', 'own_types']));
    }
}
