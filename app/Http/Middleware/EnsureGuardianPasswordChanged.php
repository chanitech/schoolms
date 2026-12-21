<?php

namespace App\Http\Middleware;

use App\Http\Controllers\GuardianLoginController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A parent who signed in with the first password (their phone number)
 * chooses their own before using the parent portal.
 */
class EnsureGuardianPasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->get(GuardianLoginController::MUST_CHANGE_PASSWORD)
            && ! $request->routeIs('guardian.password.*')) {
            return redirect()->route('guardian.password.edit');
        }

        return $next($request);
    }
}
