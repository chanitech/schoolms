<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Services\PhoneLogin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Parents sign in on the one sign-in page with staff (/login). The old parent
 * address /guardian/login sends them there; its form post still works, for
 * pages and apps that kept it.
 */
class GuardianLoginController extends Controller
{
    /** Session flag: the parent signed in with the first password (their phone number). */
    public const MUST_CHANGE_PASSWORD = 'guardian_must_change_password';

    public function showLogin(Request $request)
    {
        if (Auth::check()) {
            return Auth::user()->hasRole('guardian')
                ? redirect()->route('guardian.dashboard')
                : redirect()->route('dashboard');
        }

        // Keep a message from the old form's post (a wrong password) for the page it lands on.
        $request->session()->reflash();

        return redirect()->route('login', array_filter(['school' => $request->query('school')]));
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

        $result = PhoneLogin::attempt($school, $request->phone, $request->password);

        if (! $result) {
            throw ValidationException::withMessages([
                'phone' => 'The phone number or password is incorrect.',
            ]);
        }

        $user = $result['user'];
        if (! $user->hasRole('guardian')) {
            throw ValidationException::withMessages([
                'phone' => 'This account is not registered as a parent/guardian.',
            ]);
        }

        PhoneLogin::rehashIfNeeded($user, $result['password']);
        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();
        $request->session()->put('tenant_school_id', $school->id);

        return self::afterLogin($request, $result['first_password']);
    }

    /**
     * Where a parent goes after signing in: with the first password (the
     * phone number) they choose their own before using the portal.
     */
    public static function afterLogin(Request $request, bool $firstPassword)
    {
        if ($firstPassword) {
            $request->session()->put(self::MUST_CHANGE_PASSWORD, true);

            return redirect()->route('guardian.password.edit');
        }

        return redirect()->intended(route('guardian.dashboard', absolute: false));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
