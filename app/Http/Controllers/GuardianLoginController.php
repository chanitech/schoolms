<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GuardianLoginController extends Controller
{
    /** Failed logins allowed per phone number and IP address per minute. */
    public const MAX_ATTEMPTS = 5;

    public function showLogin()
    {
        if (Auth::check()) {
            // The mobile app opens on this page, so already-signed-in staff
            // land here too — send them to their own dashboard instead of
            // showing them a login form they don't need.
            return Auth::user()->hasRole('guardian')
                ? redirect()->route('guardian.dashboard')
                : redirect()->route('dashboard');
        }

        return view('guardian.login');
    }

    public function login(Request $request)
    {
        $request->validate([
            'school_code' => 'required|string',
            'phone'       => 'required|string',
            'password'    => 'required|string',
        ], [
            'school_code.required' => 'School code is required.',
            'phone.required'    => 'Phone number is required.',
            'password.required' => 'Password is required.',
        ]);

        $school = School::where('slug', Str::lower(trim($request->school_code)))->first();

        if (! $school) {
            throw ValidationException::withMessages([
                'school_code' => "We couldn't find a school with that code.",
            ]);
        }

        // Normalize phone: strip spaces/dashes so "0712 345 678" matches "0712345678"
        $phone = User::normalizePhone($request->phone);

        $throttleKey = 'guardian-login:'.$phone.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'phone' => 'Too many login attempts. Please try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        // Bypass BelongsToSchool scope — look up globally by phone, then
        // enforce the school-code match below. Without this, the lookup was
        // silently filtered by whatever tenant happened to already be bound.
        $user = User::withoutSchoolScope()->where('phone', $phone)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'phone' => 'The phone number or password is incorrect.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        if (! $user->hasRole('guardian')) {
            throw ValidationException::withMessages([
                'phone' => 'This account is not registered as a parent/guardian.',
            ]);
        }

        if ((int) $user->school_id !== (int) $school->id) {
            throw ValidationException::withMessages([
                'school_code' => 'This account does not belong to this school.',
            ]);
        }

        // A phone number is not a secret: an account still using it as its
        // password must choose a new one (and confirm a child) first.
        if (! $user->must_change_password && $user->isPhoneNumber($request->password)) {
            $user->forceFill(['must_change_password' => true])->save();
        }

        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();
        $request->session()->put('tenant_school_id', $school->id);

        return $user->must_change_password
            ? redirect()->route('password.setup')
            : redirect()->route('guardian.dashboard');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('guardian.login');
    }
}
