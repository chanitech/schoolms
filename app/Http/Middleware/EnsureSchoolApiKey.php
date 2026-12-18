<?php

namespace App\Http\Middleware;

use App\Models\School;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a school's website on the public API routes that carry a
 * {schoolSlug}: the X-API-Key header must be THAT school's own key
 * (schools.public_api_key, issued with `php artisan school:api-key`), so one
 * school's key can never read or write another school's students.
 *
 * Rollout: a school that has not been issued its own key yet still accepts
 * the shared PUBLIC_API_KEY, so nothing breaks on deploy. Once a school has
 * its own key, the shared key stops working for it.
 */
class EnsureSchoolApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $school = School::where('slug', $this->slug($request))->first();
        $given = (string) $request->header('X-API-Key');

        if (! $school || $given === '') {
            return $this->unauthorized();
        }

        if ($school->public_api_key) {
            if (! hash_equals($school->public_api_key, $given)) {
                return $this->unauthorized();
            }

            return $next($request);
        }

        $shared = config('services.public_api.key');

        if (! $shared || ! hash_equals($shared, $given)) {
            return $this->unauthorized();
        }

        Log::notice('Public API called with the shared key; issue this school its own key with `php artisan school:api-key`.', [
            'school' => $school->slug,
            'path'   => $request->path(),
        ]);

        return $next($request);
    }

    private function slug(Request $request): string
    {
        $slug = (string) $request->route('schoolSlug');

        // Same aliases School::resolveBySlug() accepts.
        return School::canonicalSlug($slug);
    }

    private function unauthorized(): Response
    {
        // Same answer for an unknown school and a wrong key.
        return response()->json(['message' => 'Unauthorized'], 401);
    }
}
