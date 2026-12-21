<?php

namespace App\Imports;

use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\GuardianLinker;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Students from an Excel sheet, one row per student. The school writes names,
 * not database numbers:
 *
 * - `class`: the class name as in ShulePRO ("Form 1"); `class_id` still works.
 * - `academic_session`: the session's name; empty means the current session.
 * - `guardian_phone` (and `guardian_name`, `guardian_relation`): the student
 *   joins the guardian with that number (last nine digits, so brothers and
 *   sisters share one), or a new guardian is made. Without a name the new
 *   guardian is "Mzazi wa <student>" until the parent registers on the school
 *   website. `guardian_id` still works.
 * - `gender` is male or female (M, F, ME, KE also work) and `date_of_birth` a
 *   date (2011-05-15, 15/05/2011, 15/5/2011, 15 May 2011 or an Excel date):
 *   both are required, and a wrong one is shown as written.
 *
 * Each row is saved on its own: a bad row is reported and the others are kept.
 */
class StudentsImport implements ToCollection, WithHeadingRow
{
    /** Rows whose admission number starts with this are the template's examples. */
    public const EXAMPLE_PREFIX = 'EXAMPLE';

    private int $successCount = 0;

    /** @var array<int, string> */
    private array $errors = [];

    /** @var array{linked: int, created: int} */
    private array $guardians = ['linked' => 0, 'created' => 0];

    /** @var array<int, true> classes that received students */
    private array $classIds = [];

    private ?School $school;

    public function __construct(private bool $skipDuplicates = true)
    {
        $this->school = app()->bound('currentSchool') ? app('currentSchool') : null;
    }

    public function collection(Collection $rows): void
    {
        if (! $this->school) {
            $this->errors[] = 'No school is selected.';

            return;
        }

        foreach ($rows as $index => $row) {
            $line = $index + 2;   // the first row holds the column names
            $row = collect($row)->map(fn ($value) => is_string($value) ? trim($value) : $value);

            if ($row->filter(fn ($value) => $value !== null && $value !== '')->isEmpty()) {
                continue;
            }

            try {
                $this->importRow($row, $line);
            } catch (Throwable $e) {
                report($e);
                $this->errors[] = "Row {$line}: could not be saved ({$e->getMessage()})";
            }
        }
    }

    private function importRow(Collection $row, int $line): void
    {
        $admissionNo = $this->text($row->get('admission_no'));
        if ($admissionNo === null) {
            $this->errors[] = "Row {$line}: the admission number is missing";

            return;
        }
        if (Str::startsWith(Str::upper($admissionNo), self::EXAMPLE_PREFIX)) {
            return;
        }
        $label = "Row {$line} ({$admissionNo})";

        if (Student::withTrashed()->withoutGlobalScope('school')->where('school_id', $this->school->id)->where('admission_no', $admissionNo)->exists()) {
            $this->errors[] = $this->skipDuplicates
                ? "Skipped duplicate admission_no: {$admissionNo}"
                : "{$label}: a student with this admission number already exists";

            return;
        }

        $problems = [];
        $firstName = $this->text($row->get('first_name'));
        $lastName = $this->text($row->get('last_name'));
        if ($firstName === null) {
            $problems[] = 'first name is missing';
        }
        if ($lastName === null) {
            $problems[] = 'last name is missing';
        }

        $gender = $this->gender($row->get('gender'));
        if ($gender === null) {
            $problems[] = 'gender must be male or female';
        }

        $birthDate = $this->date($row->get('date_of_birth'));
        if ($birthDate === null) {
            $written = $this->text($row->get('date_of_birth'));
            $problems[] = $written === null
                ? 'date of birth is empty'
                : "date of birth \"{$written}\" is not a date (write it as 2011-05-15)";
        } elseif ($birthDate > now()->toDateString()) {
            $problems[] = "date of birth {$birthDate} is in the future";
        }

        $classId = $this->classId($row, $problems);
        $sessionId = $this->sessionId($row, $problems);
        $dormitoryId = $this->number($row->get('dormitory_id'));

        $guardianId = $this->number($row->get('guardian_id'));
        if ($guardianId !== null && ! Guardian::withoutGlobalScope('school')->where('school_id', $this->school->id)->whereKey($guardianId)->exists()) {
            $problems[] = "guardian_id {$guardianId} is not a guardian of this school";
        }
        $guardianPhones = $this->phones($row->get('guardian_phone'));
        if ($guardianId === null && $this->text($row->get('guardian_phone')) !== null && $guardianPhones === []) {
            $problems[] = 'the guardian phone is not a phone number';
        }

        if ($problems !== []) {
            $this->errors[] = "{$label}: ".implode('; ', $problems);

            return;
        }

        DB::transaction(function () use ($row, $admissionNo, $firstName, $lastName, $gender, $birthDate, $classId, $sessionId, $dormitoryId, $guardianId, $guardianPhones) {
            $student = Student::withoutGlobalScope('school')->create([
                'school_id' => $this->school->id,
                'admission_no' => $admissionNo,
                'first_name' => $firstName,
                'middle_name' => $this->text($row->get('middle_name')),
                'last_name' => $lastName,
                'gender' => $gender,
                'date_of_birth' => $birthDate,
                'class_id' => $classId,
                'academic_session_id' => $sessionId,
                'dormitory_id' => $dormitoryId,
                'guardian_id' => $guardianId,
                'admission_date' => $this->date($row->get('admission_date')),
                'phone' => PhoneNumber::local($this->text($row->get('phone'))),
                'address' => $this->text($row->get('address')),
                'status' => 'active',
            ]);

            if ($guardianId === null && $guardianPhones !== []) {
                $student->guardian_id = $this->guardianFor($student, $guardianPhones, $row)->id;
                $student->save();
            }
        });

        $this->successCount++;
        $this->classIds[$classId] = true;
    }

    /**
     * The guardian with one of these numbers (the one a parent logs in with
     * first), or a new one. A placeholder "Mzazi wa …" guardian takes the
     * name from the sheet.
     *
     * @param  array<int, string>  $phones  normal form, main number first
     */
    private function guardianFor(Student $student, array $phones, Collection $row): Guardian
    {
        $keys = array_map([PhoneNumber::class, 'key'], $phones);
        $name = $this->text($row->get('guardian_name'));
        $relation = $this->text($row->get('guardian_relation'));

        $existing = Guardian::withoutGlobalScope('school')
            ->where('school_id', $this->school->id)
            ->whereNotNull('phone')
            ->where(function ($query) use ($keys) {
                foreach ($keys as $key) {
                    $query->orWhere('phone', 'like', '%'.substr($key, -3));
                }
            })
            ->orderByRaw('user_id is null')
            ->orderBy('id')
            ->get()
            ->first(fn (Guardian $guardian) => in_array(PhoneNumber::key($guardian->phone), $keys, true));

        if ($existing) {
            if ($name !== null && GuardianLinker::isPlaceholder($existing)) {
                [$existing->first_name, $existing->last_name] = $this->splitName($name);
                if ($relation !== null) {
                    $existing->relation_to_student = $relation;
                }
                $existing->save();
            }
            $this->guardians['linked']++;

            return $existing;
        }

        if ($name !== null) {
            [$first, $last] = $this->splitName($name);
        } else {
            $first = GuardianLinker::PLACEHOLDER_FIRST_NAME;
            $last = Str::limit('wa '.Str::title(Str::lower("{$student->first_name} {$student->last_name}")), 250, '');
        }

        $this->guardians['created']++;

        return Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id,
            'first_name' => $first,
            'last_name' => $last,
            'relation_to_student' => $relation ?? 'Parent/Guardian',
            'phone' => $phones[0],
        ]);
    }

    /** @return array{0: string, 1: string} the first name, then the rest */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name));
        $first = array_shift($parts);

        return [Str::limit($first, 250, ''), Str::limit(implode(' ', $parts) ?: '-', 250, '')];
    }

    /** @param array<int, string> $problems */
    private function classId(Collection $row, array &$problems): ?int
    {
        $id = $this->number($row->get('class_id'));
        $name = $this->text($row->get('class'));

        if ($id !== null) {
            if (! SchoolClass::withoutGlobalScope('school')->where('school_id', $this->school->id)->whereKey($id)->exists()) {
                $problems[] = "class_id {$id} is not a class of this school";
            }

            return $id;
        }
        if ($name === null) {
            return null;
        }

        $wanted = $this->comparable($name);
        $class = SchoolClass::withoutGlobalScope('school')->where('school_id', $this->school->id)->get()
            ->first(fn (SchoolClass $class) => $this->comparable($class->name) === $wanted);

        if (! $class) {
            $problems[] = "there is no class named \"{$name}\"";

            return null;
        }

        return $class->id;
    }

    /** @param array<int, string> $problems */
    private function sessionId(Collection $row, array &$problems): ?int
    {
        $id = $this->number($row->get('academic_session_id'));
        $name = $this->text($row->get('academic_session'));

        if ($id !== null) {
            return $id;
        }
        if ($name === null) {
            return AcademicSession::current()?->id;
        }

        $wanted = $this->comparable($name);
        $session = AcademicSession::withoutGlobalScope('school')->where('school_id', $this->school->id)->get()
            ->first(fn (AcademicSession $session) => $this->comparable((string) $session->name) === $wanted);

        if (! $session) {
            $problems[] = "there is no academic session named \"{$name}\"";

            return null;
        }

        return $session->id;
    }

    private function gender(mixed $value): ?string
    {
        return match (Str::lower((string) $this->text($value))) {
            'male', 'm', 'boy', 'me', 'mwanaume', 'mvulana' => 'male',
            'female', 'f', 'girl', 'ke', 'mwanamke', 'msichana' => 'female',
            default => null,
        };
    }

    /**
     * A date as Y-m-d, from an Excel date, 2011-05-15, 2011/5/15, 15/05/2011,
     * 15-5-2011, 15.5.2011 (day first, as in Tanzania; 5/15/2011 is read
     * month first because there is no month 15) or 15 May 2011.
     */
    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }
        if (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^\d+(\.\d+)?$/', trim($value)))) {
            // An Excel date: day 10000 is 1927, day 80000 is 2119. A bare year is no date of birth.
            if ((float) $value < 10000 || (float) $value > 80000) {
                return null;
            }

            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->toDateString();
        }

        $text = preg_replace('/\s+/', ' ', trim((string) $value));

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $text, $m)) {
            return $this->validDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $text, $m)) {
            [$first, $second, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];

            return $second > 12 && $first <= 12
                ? $this->validDate($year, $first, $second)
                : $this->validDate($year, $second, $first);
        }
        if (preg_match('/[a-z]/i', $text)) {
            foreach (['j F Y', 'j M Y', 'j-M-Y', 'j-F-Y', 'F j, Y', 'M j, Y', 'F j Y', 'M j Y'] as $format) {
                try {
                    $date = Carbon::createFromFormat('!'.$format, $text);
                    if ($date && Str::lower($date->format($format)) === Str::lower($text)) {
                        return $date->toDateString();
                    }
                } catch (Throwable) {
                    // try the next format
                }
            }
        }

        return null;
    }

    private function validDate(int $year, int $month, int $day): ?string
    {
        return $year >= 1900 && checkdate($month, $day, $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }

    /** @return array<int, string> the numbers in normal form, as written: "0713…/0754…" gives two */
    private function phones(mixed $value): array
    {
        $numbers = preg_split('/[\/,;]+/', (string) $this->text($value));

        return array_values(array_unique(array_filter(array_map(
            fn ($number) => PhoneNumber::key($number) ? PhoneNumber::local($number) : null,
            $numbers,
        ))));
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function number(mixed $value): ?int
    {
        $text = $this->text($value);

        return $text !== null && ctype_digit($text) ? (int) $text : null;
    }

    /** "Form 1", "form  1" and "FORM 1" are one class. */
    private function comparable(string $name): string
    {
        return Str::lower(preg_replace('/\s+/', ' ', trim($name)));
    }

    public function getSuccessCount(): int
    {
        return $this->successCount;
    }

    /** @return array<int, string> */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /** @return array{linked: int, created: int} */
    /** @return list<int> the classes the imported students went into */
    public function classIds(): array
    {
        return array_keys($this->classIds);
    }

    public function guardians(): array
    {
        return $this->guardians;
    }
}
