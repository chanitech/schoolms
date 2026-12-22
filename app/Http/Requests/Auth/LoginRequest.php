<?php

namespace App\Http\Requests\Auth;

use App\Models\School;
use App\Models\User;
use App\Services\PhoneLogin;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    // Set by authenticate() so the controller can read which school was
    // resolved from the entered code without a second lookup.
    public ?School $resolvedSchool = null;

    // Set by authenticate(): signed in with the phone number as password (a
    // parent's first password), so a parent chooses their own next.
    public bool $firstPassword = false;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'school_code' => ['required', 'string'],
            'email'       => ['required', 'string'],
            'password'    => ['required', 'string'],
        ];
    }

    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $schoolCode = Str::lower(trim($this->input('school_code')));
        $school     = School::where('slug', $schoolCode)->first();

        if (! $school) {
            RateLimiter::hit($this->throttleKey());
            throw ValidationException::withMessages([
                'school_code' => "We couldn't find a school with that code.",
            ]);
        }

        $credential = trim($this->input('email'));
        $password   = $this->input('password');

        if (str_contains($credential, '@')) {
            // Bypass BelongsToSchool scope — we look up by email globally,
            // then enforce the school-code match below.
            $user = User::withoutSchoolScope()->where('email', $credential)->first();
            if ($user && ! Hash::check($password, $user->password)) {
                $user = null;
            }
            $matched = $password;
        } else {
            // A phone number, written any way: staff and parents of this school.
            $result = PhoneLogin::attempt($school, $credential, $password);
            $user = $result['user'] ?? null;
            $this->firstPassword = (bool) ($result['first_password'] ?? false);
            $matched = $result['password'] ?? '';
        }

        if (! $user) {
            RateLimiter::hit($this->throttleKey());
            throw ValidationException::withMessages([
                'email' => 'The email or phone number, or the password, is incorrect.',
            ]);
        }

        $this->enforceSchoolCodeMatch($user, $school);

        $this->resolvedSchool = $school;
        PhoneLogin::rehashIfNeeded($user, $matched);
        Auth::login($user, $this->boolean('remember'));

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * The entered School Code is now the source of truth for which tenant
     * this login belongs to — reject if the account belongs to a different
     * school. Applies to every account, including super admins: a
     * super-admin login must match that account's own school_id just like
     * anyone else. (Cross-school management still works via the dedicated
     * SuperAdmin routes/scopes, which bypass tenant scoping independently
     * of this login check.)
     */
    private function enforceSchoolCodeMatch(User $user, School $school): void
    {
        if ((int) $user->school_id !== (int) $school->id) {
            throw ValidationException::withMessages([
                'school_code' => 'This account does not belong to this school.',
            ]);
        }
    }

    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->input('email', '')) . '|' . $this->ip());
    }
}
