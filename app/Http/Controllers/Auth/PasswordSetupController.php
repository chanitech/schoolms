<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequirePasswordChange;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * First-login step for accounts with a temporary password, or with their
 * phone number as password (the old default). The person chooses their own
 * password before they can use the account.
 *
 * A phone number is not a secret, so a parent whose password is still their
 * phone number must also confirm one of their children (admission number
 * and date of birth, the same check as self-registration) — otherwise
 * anyone who knows a parent's phone number could take over the account.
 */
class PasswordSetupController extends Controller
{
    public const MAX_FAILED_CHILD_CHECKS = 5;

    private const FAILED_CHILD_CHECKS_DECAY = 3600;

    private const CHILD_PROOF_SESSION_KEY = 'password_setup_child_proof';

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user->must_change_password) {
            return $this->home($user);
        }

        return view('auth.set-password', [
            'isGuardian'      => $user->hasRole('guardian'),
            'needsChildProof' => $this->needsChildProof($request, $user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->must_change_password) {
            return $this->home($user);
        }

        $needsChildProof = $this->needsChildProof($request, $user);

        $request->validate([
            'childAdmissionNo' => [Rule::requiredIf($needsChildProof), 'nullable', 'string', 'max:50'],
            'childDateOfBirth' => [Rule::requiredIf($needsChildProof), 'nullable', 'date'],
            'password'         => ['required', 'string', 'confirmed', Password::min(8)],
        ], [
            'childAdmissionNo.required' => "Enter your child's admission number.",
            'childDateOfBirth.required' => "Enter your child's date of birth.",
        ]);

        if ($user->isPhoneNumber($request->password)) {
            throw ValidationException::withMessages([
                'password' => "Don't use your phone number as your password: other people may know it.",
            ]);
        }

        if (Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'Choose a new password, different from the one you were given.',
            ]);
        }

        if ($needsChildProof) {
            $this->checkChild($user, $request->childAdmissionNo, $request->childDateOfBirth);
        }

        // Keep "keep me logged in" if it was on, with a fresh token so
        // remember-me cookies issued for the old password stop working.
        $remember = $request->cookies->has(Auth::guard('web')->getRecallerName());

        $user->forceFill([
            'password'             => Hash::make($request->password),
            'must_change_password' => false,
            'remember_token'       => Str::random(60),
        ])->save();

        $request->session()->forget([RequirePasswordChange::SESSION_KEY, self::CHILD_PROOF_SESSION_KEY]);
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        return $this->home($user)->with('success', 'Your new password is set.');
    }

    /**
     * Only parents whose password is still their phone number. Worked out
     * once per session (it costs a hash check per phone number on file).
     */
    private function needsChildProof(Request $request, User $user): bool
    {
        if (! $user->hasRole('guardian')) {
            return false;
        }

        $fingerprint = RequirePasswordChange::fingerprint($user);
        $cached = $request->session()->get(self::CHILD_PROOF_SESSION_KEY);

        if (is_array($cached) && ($cached['for'] ?? null) === $fingerprint) {
            return (bool) $cached['needed'];
        }

        $needed = $user->passwordIsPhoneNumber();
        $request->session()->put(self::CHILD_PROOF_SESSION_KEY, ['for' => $fingerprint, 'needed' => $needed]);

        return $needed;
    }

    private function checkChild(User $user, string $admissionNo, string $dateOfBirth): void
    {
        $throttleKey = 'password-setup-child:'.$user->id;

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_FAILED_CHILD_CHECKS)) {
            throw ValidationException::withMessages([
                'childAdmissionNo' => 'Too many unsuccessful attempts. Please try again later or contact the school office.',
            ]);
        }

        $guardianIds = Guardian::withoutSchoolScope()->where('user_id', $user->id)->pluck('id');

        $student = Student::withoutSchoolScope()
            ->where('school_id', $user->school_id)
            ->whereIn('guardian_id', $guardianIds)
            ->where('admission_no', trim($admissionNo))
            ->where('status', 'active')
            ->first();

        if (! $student || ! $this->sameDay($student->date_of_birth, $dateOfBirth)) {
            RateLimiter::hit($throttleKey, self::FAILED_CHILD_CHECKS_DECAY);

            Log::warning('Password setup: child details did not match', [
                'user_id'      => $user->id,
                'admission_no' => $admissionNo,
            ]);

            throw ValidationException::withMessages([
                'childAdmissionNo' => "These details don't match a student linked to your account.",
            ]);
        }

        RateLimiter::clear($throttleKey);
    }

    private function sameDay(mixed $onFile, string $given): bool
    {
        if (! $onFile) {
            return false;
        }

        try {
            return Carbon::parse($onFile)->isSameDay(Carbon::parse($given));
        } catch (\Throwable) {
            return false;
        }
    }

    private function home(User $user): RedirectResponse
    {
        return redirect()->route($user->hasRole('guardian') ? 'guardian.dashboard' : 'dashboard');
    }
}
