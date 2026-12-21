<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GuardianLoginController extends Controller
{
    /** Session flag: the parent signed in with the first password (their phone number). */
    public const MUST_CHANGE_PASSWORD = 'guardian_must_change_password';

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

        // The number may be written any way (0713…, +255 713…, 255713…, with
        // spaces): accounts of this school whose number has the same last
        // nine digits are the candidates. A parent account is tried first.
        $key = PhoneNumber::key($request->phone);
        $candidates = $key === null ? collect() : User::withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('phone', 'like', '%'.substr($key, -3))
            ->get()
            ->filter(fn (User $u) => PhoneNumber::key($u->phone) === $key)
            ->sortByDesc(fn (User $u) => $u->hasRole('guardian'));

        // The first password is the phone number, saved the way it was written
        // when the account was made; typed in any form it still works.
        $typedThePhone = $key !== null && PhoneNumber::key($request->password) === $key;
        $user = $candidates->first(function (User $u) use ($request, $typedThePhone, $key) {
            $tries = [$request->password];
            if ($typedThePhone) {
                $tries = array_merge($tries, [$u->phone, preg_replace('/[\s\-\(\)]+/', '', (string) $u->phone), '0'.$key, '255'.$key, '+255'.$key]);
            }
            foreach (array_unique(array_filter($tries)) as $password) {
                if (Hash::check($password, $u->password)) {
                    return true;
                }
            }

            return false;
        });

        if (! $user) {
            throw ValidationException::withMessages([
                'phone' => 'The phone number or password is incorrect.',
            ]);
        }

        if (! $user->hasRole('guardian')) {
            throw ValidationException::withMessages([
                'phone' => 'This account is not registered as a parent/guardian.',
            ]);
        }

        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();
        $request->session()->put('tenant_school_id', $school->id);

        // Signed in with the phone number as password (the first password):
        // the parent chooses their own before using the portal.
        if ($typedThePhone) {
            $request->session()->put(self::MUST_CHANGE_PASSWORD, true);

            return redirect()->route('guardian.password.edit');
        }

        return redirect()->route('guardian.dashboard');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('guardian.login');
    }
}
