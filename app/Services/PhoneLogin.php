<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * Signing in with a phone number, for staff and parents alike, within one
 * school:
 *
 * - The number may be written any way (0713…, +255 713…, 255713…, with
 *   spaces): accounts of the school whose number (their own, or their staff
 *   or guardian record's) has the same last nine digits are the candidates.
 * - A parent's first password is their phone number, saved the way it was
 *   written when the account was made; typed in any form it still works.
 * - A guardian the school has (from the fees sheet or added by staff) with
 *   no account yet gets one the first time they sign in with their number
 *   as both phone and password.
 */
class PhoneLogin
{
    /**
     * @return array{user: User, first_password: bool, password: string}|null
     *         first_password: they signed in with their phone number as
     *         password (a parent then chooses their own); password: the
     *         written form of it that matched the saved one
     */
    public static function attempt(School $school, string $phone, string $password): ?array
    {
        $key = PhoneNumber::key($phone);
        if ($key === null) {
            return null;
        }

        $candidates = self::candidates($school, $key);
        $typedThePhone = PhoneNumber::key($password) === $key;

        $matched = null;
        $user = $candidates->first(function (User $u) use ($password, $typedThePhone, $key, &$matched) {
            $tries = [$password];
            if ($typedThePhone) {
                $tries = array_merge($tries, [$u->phone, preg_replace('/[\s\-\(\)]+/', '', (string) $u->phone), '0'.$key, '255'.$key, '+255'.$key]);
            }
            foreach (array_unique(array_filter($tries)) as $try) {
                if (Hash::check($try, $u->password)) {
                    $matched = $try;

                    return true;
                }
            }

            return false;
        });

        if (! $user && $typedThePhone && $candidates->isEmpty()) {
            $user = self::firstLogin($school, $key);
            $matched = '0'.$key;
        }

        return $user ? ['user' => $user, 'first_password' => $typedThePhone, 'password' => (string) $matched] : null;
    }

    /**
     * Saves the password again with the server's current bcrypt cost
     * (BCRYPT_ROUNDS) when it was saved with another, as Laravel does for
     * its own sign-in. Every sign-in checks the password at the cost it was
     * saved with: about 0.25 s of server time at 12, a quarter of that at 10.
     */
    public static function rehashIfNeeded(User $user, string $plain): void
    {
        if ($plain === '' || ! Hash::needsRehash($user->password)) {
            return;
        }

        $user->forceFill(['password' => Hash::make($plain)])->saveQuietly();
    }

    /** @return Collection<int, User> the school's accounts with this number, parents first */
    private static function candidates(School $school, string $key): Collection
    {
        $like = '%'.substr($key, -3);
        $matches = fn ($phone) => PhoneNumber::key($phone) === $key;

        $linked = collect()
            ->merge(Staff::withoutSchoolScope()->where('school_id', $school->id)->whereNotNull('user_id')->where('phone', 'like', $like)->get()->filter(fn ($s) => $matches($s->phone))->pluck('user_id'))
            ->merge(Guardian::withoutSchoolScope()->where('school_id', $school->id)->whereNotNull('user_id')->where('phone', 'like', $like)->get()->filter(fn ($g) => $matches($g->phone))->pluck('user_id'));

        return User::withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where(fn ($q) => $q->where('phone', 'like', $like)->orWhereIn('id', $linked->all() ?: [0]))
            ->get()
            ->filter(fn (User $u) => $matches($u->phone) || $linked->contains($u->id))
            ->sortByDesc(fn (User $u) => $u->hasRole('guardian'))
            ->values();
    }

    /**
     * The parent account of the school's guardian with this number that has
     * none yet: the guardian with the most students, then the oldest. Phone
     * and first password are the number in its normal form, 0713….
     */
    private static function firstLogin(School $school, string $key): ?User
    {
        $guardian = Guardian::withoutGlobalScope('school')
            ->where('school_id', $school->id)
            ->whereNull('user_id')
            ->where('phone', 'like', '%'.substr($key, -3))
            ->withCount(['students' => fn ($q) => $q->withoutGlobalScope('school')])
            ->get()
            ->filter(fn (Guardian $g) => PhoneNumber::key($g->phone) === $key)
            ->sortBy([['students_count', 'desc'], ['id', 'asc']])
            ->first();

        if (! $guardian) {
            return null;
        }

        $phone = '0'.$key;

        return DB::transaction(function () use ($school, $guardian, $phone) {
            $user = User::create([
                'school_id'  => $school->id,
                'first_name' => $guardian->first_name,
                'last_name'  => $guardian->last_name,
                'name'       => trim("{$guardian->first_name} {$guardian->last_name}"),
                'email'      => self::freeEmail($guardian->email, $phone, $school),
                'phone'      => $phone,
                'password'   => Hash::make($phone),
            ]);

            Role::firstOrCreate(['name' => 'guardian', 'guard_name' => 'web']);
            $user->assignRole('guardian');

            $guardian->user_id = $user->id;
            $guardian->save();

            return $user;
        });
    }

    /** The guardian's own email when no account has it, else guardian.0713…@parents.<school>.local. */
    private static function freeEmail(?string $email, string $phone, School $school): string
    {
        if ($email && ! User::withoutSchoolScope()->where('email', $email)->exists()) {
            return $email;
        }

        $base = "guardian.{$phone}";
        $candidate = "{$base}@parents.{$school->slug}.local";
        for ($n = 2; User::withoutSchoolScope()->where('email', $candidate)->exists(); $n++) {
            $candidate = "{$base}.{$n}@parents.{$school->slug}.local";
        }

        return $candidate;
    }
}
