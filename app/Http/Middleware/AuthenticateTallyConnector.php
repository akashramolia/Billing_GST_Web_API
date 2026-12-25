<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\TallySync\Connections;
use App\Models\Company;
use App\Models\TallyConnection;
use App\Support\Tenancy\CurrentCompany;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Finds the connection behind the connector's token and works in its company only (SECURITY §1). */
final class AuthenticateTallyConnector
{
    public function __construct(private readonly CurrentCompany $current, private readonly Connections $connections) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $connection = strlen($token) === 64
            ? TallyConnection::query()->withoutGlobalScopes()->where('token_hash', Connections::hash($token))->first()
            : null;
        $company = $connection !== null ? Company::query()->find($connection->company_id) : null;
        if ($connection === null || $company === null) {
            throw new AuthenticationException;
        }
        $account = $company->account;
        if ($account === null || $account->isSuspended() || $account->deletion_requested_at !== null || ! $this->connections->allowed($company)) {
            return response()->json(['message' => 'Tally sync is not on for this account.', 'code' => 'ACCOUNT_SUSPENDED'], 403);
        }
        $this->current->set($company);
        $request->attributes->set('tally_connection', $connection);

        return $next($request);
    }
}
