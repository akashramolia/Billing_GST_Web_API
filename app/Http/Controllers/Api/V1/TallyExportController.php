<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Export\TallySalesExportActions;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** GET /companies/{c}/exports/tally-sales?from&to&voucher_type: sales invoices as an XML file to import into Tally (module 20). */
final class TallyExportController extends Controller
{
    public function sales(Request $request, Company $company, TallySalesExportActions $actions): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $actions->download($company, $user, $request->only(['from', 'to', 'voucher_type']));
    }
}
