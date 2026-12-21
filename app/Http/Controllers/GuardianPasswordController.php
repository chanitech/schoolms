<?php

namespace App\Http\Controllers;

use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Parents choose their own password. The first password is their phone
 * number; after signing in with it they come here before anything else
 * (EnsureGuardianPasswordChanged), and can come back from the menu.
 */
class GuardianPasswordController extends Controller
{
    public function edit(Request $request)
    {
        return view('guardian.password', [
            'mustChange' => (bool) $request->session()->get(GuardianLoginController::MUST_CHANGE_PASSWORD),
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        $mustChange = (bool) $request->session()->get(GuardianLoginController::MUST_CHANGE_PASSWORD);

        $request->validate([
            // Just signed in with the first password: no need to type it again.
            'current_password' => $mustChange ? 'nullable' : 'required|string',
            'password' => 'required|string|min:6|confirmed',
        ], [
            'password.min' => 'The new password must have at least 6 characters.',
            'password.confirmed' => 'The two new passwords are not the same.',
        ]);

        if (! $mustChange && ! Hash::check((string) $request->current_password, $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is not correct.']);
        }
        if (PhoneNumber::key($request->password) !== null && PhoneNumber::key($request->password) === PhoneNumber::key($user->phone)) {
            throw ValidationException::withMessages(['password' => 'Choose a password that is not your phone number.']);
        }

        $user->forceFill(['password' => Hash::make($request->password)])->save();
        $request->session()->forget(GuardianLoginController::MUST_CHANGE_PASSWORD);

        return redirect()->route('guardian.dashboard')->with('success', 'Your password has been changed. Use it the next time you sign in.');
    }
}
