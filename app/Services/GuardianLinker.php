<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use Illuminate\Support\Str;

/**
 * Links students to guardians from the parents' phone numbers on the
 * accountant's year-end fees sheet, which is the reference for who pays.
 *
 * - Guardians are matched on the last nine digits of a number, so 0754…,
 *   255754… and +255 754… are one guardian, and brothers and sisters on the
 *   same number share one guardian. A student's numbers are one family, so
 *   a sibling listed with only the second number joins the same guardian.
 *   Nothing is created twice.
 * - A number with no guardian yet gets one, named "Mzazi wa <student>" (so
 *   SMS greet "Habari Mzazi") until the parent registers on the school
 *   website, which keeps this guardian and puts the parent's name on it.
 * - A student whose guardian has another number is moved to the sheet's
 *   number, except when that guardian has a parent login: the parent keeps
 *   access, and the sheet's numbers still open the fees on the website.
 *
 * With $save false nothing is written; the report says what would happen.
 */
class GuardianLinker
{
    public const PLACEHOLDER_FIRST_NAME = 'Mzazi';

    /** @var array<string, Guardian|string> phone key => guardian, or 'new' for one only planned (checking) */
    private array $byKey = [];

    /** @var array{already: int, to_existing: int, to_new: int, created: int, no_phone: int, moved: array<int, string>, kept: array<int, string>} */
    private array $report = ['already' => 0, 'to_existing' => 0, 'to_new' => 0, 'created' => 0, 'no_phone' => 0, 'moved' => [], 'kept' => []];

    public function __construct(private School $school, private bool $save)
    {
        $guardians = Guardian::withoutGlobalScope('school')->where('school_id', $school->id)->orderBy('id')->get();
        foreach ($guardians as $guardian) {
            $key = Student::phoneKey($guardian->phone);
            if ($key === null) {
                continue;
            }
            // Where the same number is on two guardians already, prefer the one a parent logs in with.
            $current = $this->byKey[$key] ?? null;
            if (! $current || (! $current->user_id && $guardian->user_id)) {
                $this->byKey[$key] = $guardian;
            }
        }
    }

    public static function isPlaceholder(Guardian $guardian): bool
    {
        return $guardian->first_name === self::PLACEHOLDER_FIRST_NAME && str_starts_with((string) $guardian->last_name, 'wa ');
    }

    /** @param array<int, string> $phones the sheet's numbers for this student, main number first */
    public function link(Student $student, array $phones, string $label): void
    {
        $keys = array_values(array_unique(array_filter(array_map([Student::class, 'phoneKey'], $phones))));
        if ($keys === []) {
            $this->report['no_phone']++;

            return;
        }

        $current = $student->guardian_id
            ? Guardian::withoutGlobalScope('school')->find($student->guardian_id)
            : null;
        if ($current && in_array(Student::phoneKey($current->phone), $keys, true)) {
            $this->remember($keys, $current);
            $this->report['already']++;

            return;
        }
        if ($current && $current->user_id) {
            $this->report['kept'][] = "{$label}: guardian {$this->name($current)} ({$current->phone}) has a parent login, so they stay linked.";

            return;
        }

        $target = null;
        foreach ($keys as $key) {
            if (isset($this->byKey[$key])) {
                $target = $this->byKey[$key];
                break;
            }
        }

        if ($target === null) {
            $target = $this->save ? $this->create($student, $keys[0]) : 'new';
            $this->report['created']++;
            $this->report['to_new']++;
        } elseif ($target === 'new' || ($target instanceof Guardian && $target->wasRecentlyCreated)) {
            $this->report['to_new']++;   // a brother or sister earlier in the file
        } else {
            $this->report['to_existing']++;
        }

        // The student's other numbers belong to the same family: a brother or
        // sister listed with one of them joins this guardian too.
        $this->remember($keys, $target);

        if ($current) {
            $this->report['moved'][] = "{$label}: from {$this->name($current)} ({$current->phone}) to the sheet's number 0{$keys[0]}.";
        }

        if ($this->save) {
            $student->guardian_id = $target->id;
            $student->saveQuietly();
        }
    }

    public function report(): array
    {
        return $this->report;
    }

    /** @param array<int, string> $keys */
    private function remember(array $keys, Guardian|string $guardian): void
    {
        foreach ($keys as $key) {
            $this->byKey[$key] ??= $guardian;
        }
    }

    private function create(Student $student, string $key): Guardian
    {
        $child = Str::title(Str::lower(trim("{$student->first_name} {$student->last_name}")));

        return Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id,
            'first_name' => self::PLACEHOLDER_FIRST_NAME,
            'last_name' => Str::limit("wa {$child}", 250, ''),
            'relation_to_student' => 'Parent/Guardian',
            'phone' => '0'.$key,
        ]);
    }

    private function name(Guardian $guardian): string
    {
        return trim("{$guardian->first_name} {$guardian->last_name}");
    }
}
