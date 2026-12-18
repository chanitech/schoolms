<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\TemporaryPassword;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Parent self-registration, called server-to-server by a school's public
 * website (e.g. the Kitungwa site's /parent-registration page).
 *
 * A parent proves they know the child by giving BOTH the admission number and
 * the child's date of birth (always on file: students.date_of_birth is
 * required). Rules:
 *  - A student who has no guardian yet is linked to the registering parent.
 *  - A student who already has a guardian is NEVER re-linked from here: only
 *    the guardian on file (same phone number) may register, e.g. to get a
 *    login for a guardian record staff created. Anyone else gets 409 and is
 *    told to contact the school office, so a stranger can no longer take over
 *    a child's guardian link.
 *  - Failed admission-number/date-of-birth matches are throttled per
 *    admission number, so the date of birth can't be brute-forced.
 */
class GuardianRegistrationController extends Controller
{
    /**
     * Failed matches allowed per admission number before it is locked.
     */
    public const MAX_FAILED_ATTEMPTS = 5;

    /**
     * How long, in seconds, failed attempts are remembered (1 hour).
     */
    private const FAILED_ATTEMPTS_DECAY = 3600;

    private const ALREADY_LINKED_MESSAGE = 'This student already has a registered parent/guardian. If you are also a parent or guardian, please contact the school office.';

    public function store(Request $request, string $schoolSlug): JsonResponse
    {
        $school = School::resolveBySlug($schoolSlug);

        $validated = $request->validate([
            'parentName'       => 'required|string|max:255',
            'email'            => 'nullable|email|max:255',
            'phone'            => 'required|string|max:20',
            'childAdmissionNo' => 'required|string|max:50',
            'childDateOfBirth' => 'required|date',
        ]);

        $phone = $this->normalizePhone($validated['phone']);
        $throttleKey = 'guardian-registration:'.$school->id.':'.Str::lower(trim($validated['childAdmissionNo']));

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_FAILED_ATTEMPTS)) {
            Log::warning('Guardian self-registration locked: too many failed attempts', [
                'school'       => $schoolSlug,
                'admission_no' => $validated['childAdmissionNo'],
                'ip'           => $request->ip(),
            ]);

            return response()->json([
                'message' => 'Too many unsuccessful attempts for this admission number. Please try again later or contact the school office.',
            ], 429);
        }

        $student = Student::withoutSchoolScope()
            ->with('schoolClass')
            ->where('school_id', $school->id)
            ->where('admission_no', $validated['childAdmissionNo'])
            ->where('status', 'active')
            ->first();

        // Same message whether the admission number or the date of birth is
        // wrong, so this can't be used to discover valid admission numbers.
        if (! $student || ! $this->sameDay($student->date_of_birth, $validated['childDateOfBirth'])) {
            RateLimiter::hit($throttleKey, self::FAILED_ATTEMPTS_DECAY);

            Log::warning('Guardian self-registration: admission number and date of birth did not match', [
                'school'       => $schoolSlug,
                'admission_no' => $validated['childAdmissionNo'],
                'ip'           => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'childAdmissionNo' => "We couldn't find an active student with that admission number and date of birth. Please check both, or contact the school office.",
            ]);
        }

        RateLimiter::clear($throttleKey);

        [$firstName, $lastName] = $this->splitName($validated['parentName']);

        $current = $student->guardian_id
            ? Guardian::withoutSchoolScope()->with('user')->find($student->guardian_id)
            : null;

        if ($current && ! $this->isGuardianOnFile($current, $phone)) {
            return $this->alreadyLinked($request, $schoolSlug, $validated['childAdmissionNo'], $phone);
        }

        try {
            $plainPassword = DB::transaction(function () use ($school, $student, $current, $phone, $firstName, $lastName, $validated) {
                [$user, $plainPassword] = $this->findOrCreateUser($school, $phone, $firstName, $lastName, $validated['email'] ?? null);

                if ($current) {
                    // The guardian on file is registering. Give their guardian
                    // record a login if it has none; who the student is linked
                    // to doesn't change.
                    if (! $current->user_id) {
                        $own = Guardian::withoutSchoolScope()->where('user_id', $user->id)->first();

                        if ($own) {
                            // This phone already has a guardian profile (e.g.
                            // for a sibling): same person, so keep all their
                            // children under that one login.
                            $student->guardian_id = $own->id;
                            $student->save();
                        } else {
                            $current->user_id = $user->id;
                            $current->save();
                        }
                    }

                    return $plainPassword;
                }

                $guardian = Guardian::withoutSchoolScope()->where('user_id', $user->id)->first()
                    ?? Guardian::create([
                        'school_id'           => $school->id,
                        'user_id'             => $user->id,
                        'first_name'          => $firstName,
                        'last_name'           => $lastName,
                        'relation_to_student' => 'Parent/Guardian',
                        'phone'               => $phone,
                        'email'               => $validated['email'] ?? null,
                    ]);

                // Only link while the student still has no guardian, so two
                // simultaneous registrations can't overwrite each other.
                $linked = Student::withoutSchoolScope()
                    ->whereKey($student->id)
                    ->whereNull('guardian_id')
                    ->update(['guardian_id' => $guardian->id]);

                if (! $linked) {
                    // Rolls back the account/guardian created above.
                    throw new DomainException('already-linked');
                }

                return $plainPassword;
            });
        } catch (DomainException) {
            return $this->alreadyLinked($request, $schoolSlug, $validated['childAdmissionNo'], $phone);
        }

        $createdNewAccount = $plainPassword !== null;

        Log::info('Guardian self-registration', [
            'school'            => $schoolSlug,
            'admission_no'      => $validated['childAdmissionNo'],
            'phone'             => $phone,
            'ip'                => $request->ip(),
            'new_account'       => $createdNewAccount,
            'existing_guardian' => (bool) $current,
        ]);

        return response()->json([
            'success'      => true,
            'new_account'  => $createdNewAccount,
            'login'        => $createdNewAccount
                ? ['phone' => $phone, 'password' => $plainPassword]
                : null,
            'student'      => [
                'name'  => implode(' ', array_filter([$student->first_name, $student->middle_name, $student->last_name])),
                'class' => $student->schoolClass?->name,
            ],
            'message'      => $createdNewAccount
                ? 'Guardian account created and linked to the student.'
                : 'Existing guardian account linked to the student.',
        ]);
    }

    private function alreadyLinked(Request $request, string $schoolSlug, string $admissionNo, string $phone): JsonResponse
    {
        Log::warning('Guardian self-registration refused: student already has a different guardian', [
            'school'       => $schoolSlug,
            'admission_no' => $admissionNo,
            'phone'        => $phone,
            'ip'           => $request->ip(),
        ]);

        return response()->json(['message' => self::ALREADY_LINKED_MESSAGE], 409);
    }

    /**
     * Find the school's user with this phone, or create a guardian login.
     * Returns [user, plain password if the account was just created, else null].
     *
     * @return array{0: User, 1: string|null}
     */
    private function findOrCreateUser(School $school, string $phone, string $firstName, string $lastName, ?string $email): array
    {
        $user = User::withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('phone', $phone)
            ->first();

        $plainPassword = null;

        if (! $user) {
            // Random, never the phone number (anyone can know that). The
            // parent replaces it with their own at first login.
            $plainPassword = TemporaryPassword::generate();

            $user = User::create([
                'school_id'  => $school->id,
                'first_name' => $firstName,
                'last_name'  => $lastName,
                'name'       => trim("{$firstName} {$lastName}"),
                'email'      => $email ?? "guardian.{$phone}@parents.{$school->slug}.local",
                'phone'      => $phone,
                'password'   => Hash::make($plainPassword),
            ]);
            $user->forceFill(['must_change_password' => true])->save();
        }

        // Ensure the role is set even if a prior attempt created the user but
        // failed before assigning it (e.g. role didn't exist yet on this school).
        Role::firstOrCreate(['name' => 'guardian', 'guard_name' => 'web']);
        if (! $user->hasRole('guardian')) {
            $user->assignRole('guardian');
        }

        return [$user, $plainPassword];
    }

    /**
     * Is the registering phone the guardian already on file for the student?
     */
    private function isGuardianOnFile(Guardian $guardian, string $phone): bool
    {
        $onFile = array_filter([
            $guardian->phone ? $this->normalizePhone($guardian->phone) : null,
            $guardian->user?->phone ? $this->normalizePhone($guardian->user->phone) : null,
        ]);

        return in_array($phone, $onFile, true);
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

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/[\s\-\(\)]+/', '', $phone);
    }

    private function splitName(string $fullName): array
    {
        $parts = preg_split('/\s+/', trim($fullName), 2);

        return [$parts[0], $parts[1] ?? '-'];
    }
}
