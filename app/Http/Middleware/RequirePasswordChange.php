<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accounts flagged must_change_password (a temporary password, or a phone
 * number as password) can only reach the set-password page until they
 * choose their own password.
 */
class RequirePasswordChange
{
    /**
     * Set on a session while it is held at the set-password page, to the
     * password it was held with. If the password then changes somewhere
     * else, this session is logged out instead of being let through: it
     * never proved it knows the new password.
     */
    public const SESSION_KEY = 'password_setup_for';

    private const ALLOWED_ROUTES = [
        'password.setup', 'password.setup.store', 'logout', 'guardian.logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $heldFor = $session->get(self::SESSION_KEY);

        if ($heldFor !== null && ! hash_equals($heldFor, self::fingerprint($user))) {
            $loginRoute = $user->hasRole('guardian') ? 'guardian.login' : 'login';

            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            // The guardian login page shows 'error'; the staff one 'status'.
            return redirect()->route($loginRoute)->with(
                $loginRoute === 'guardian.login' ? 'error' : 'status',
                'Your password was changed. Please log in with the new password.'
            );
        }

        if (! $user->must_change_password) {
            return $next($request);
        }

        if ($heldFor === null) {
            $session->put(self::SESSION_KEY, self::fingerprint($user));
        }

        if ($request->routeIs(...self::ALLOWED_ROUTES)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Please choose a new password before continuing.'], 403);
        }

        return redirect()->route('password.setup');
    }

    public static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }
}
