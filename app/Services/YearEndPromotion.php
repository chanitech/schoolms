<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Moves the school's students up for the new year: Form 1 to Form 2 and so
 * on, and the top class graduates. What the student list, class bills, the
 * parent portal and the school website go by is the student's class
 * (students.class_id), so that is what moves; each moved student also gets
 * an enrollment in the new session, which marks, results and attendance use.
 * Names, guardians, bills and payments belong to the student and stay.
 *
 * - The students of every class are taken before anyone moves, so the classes
 *   never mix whatever the order.
 * - Students listed by admission number stay in their class (repeating).
 * - With $save false nothing is written; the report says what would happen.
 * - Every run keeps what it changed, so the last one can be undone. A second
 *   run into the same session is refused until that one is undone.
 */
class YearEndPromotion
{
    public const GRADUATE = 'graduate';
    public const STAY = 'stay';

    private const FOLDER = 'promotions';

    public function __construct(private School $school)
    {
    }

    /** @return Collection<int, SchoolClass> the classes, lowest first, with active_count */
    public function classes(): Collection
    {
        return SchoolClass::withoutGlobalScope('school')
            ->where('school_id', $this->school->id)
            ->withCount(['students as active_count' => fn ($q) => $q->withoutGlobalScope('school')->where('status', 'active')])
            ->get()
            ->sortBy(fn (SchoolClass $c) => [(int) $c->level, (string) $c->section, $c->name])
            ->values();
    }

    /**
     * Where a class goes by default: the class one level up in the same
     * section (or named "Form N+1"); the top class graduates.
     */
    public function defaultMove(SchoolClass $class, Collection $classes): string
    {
        $next = $classes->first(fn (SchoolClass $c) => (int) $c->level === (int) $class->level + 1
            && (string) $c->section === (string) $class->section);

        if (! $next && preg_match('/^(.*?)(\d+)\s*$/', trim($class->name), $m)) {
            $wanted = Str::lower(trim($m[1].((int) $m[2] + 1)));
            $next = $classes->first(fn (SchoolClass $c) => Str::lower(preg_replace('/\s+/', ' ', trim($c->name))) === preg_replace('/\s+/', ' ', $wanted));
        }

        return $next ? (string) $next->id : self::GRADUATE;
    }

    /**
     * @param  array<int|string, string>  $moves  class id => target class id, "graduate" or "stay"
     * @param  array<int, string>  $keep  admission numbers that stay in their class
     */
    public function run(AcademicSession $to, array $moves, array $keep, bool $save, ?int $userId = null): array
    {
        $classes = $this->classes()->keyBy('id');
        $keep = array_values(array_unique(array_filter(array_map(fn ($n) => trim((string) $n), $keep))));

        $report = ['session' => $to->name, 'classes' => [], 'moved' => 0, 'graduated' => 0, 'kept' => [], 'unknown_keep' => [], 'problems' => []];

        if ((int) $to->school_id !== (int) $this->school->id) {
            $report['problems'][] = 'That academic session is not one of this school.';

            return $report;
        }
        if ($save && $this->pending($to)) {
            $report['problems'][] = "The students have already been moved up to {$to->name}. Undo that first to move them again.";

            return $report;
        }

        $known = Student::withoutGlobalScope('school')->where('school_id', $this->school->id)
            ->whereIn('admission_no', $keep ?: ['-'])->pluck('admission_no')->all();
        $report['unknown_keep'] = array_values(array_diff($keep, $known));

        // Who moves where, decided before anything changes.
        $plan = [];
        foreach ($classes as $class) {
            $move = (string) ($moves[$class->id] ?? $moves[(string) $class->id] ?? $this->defaultMove($class, $classes));
            if ($move !== self::GRADUATE && $move !== self::STAY && ! $classes->has((int) $move)) {
                $report['problems'][] = "{$class->name}: the class to move to is not one of this school's classes.";
                continue;
            }
            if ((string) $move === (string) $class->id) {
                $move = self::STAY;
            }

            $students = Student::withoutGlobalScope('school')
                ->where('school_id', $this->school->id)
                ->where('class_id', $class->id)
                ->where('status', 'active')
                ->orderBy('admission_no')
                ->get();

            $staying = $students->filter(fn (Student $s) => in_array($s->admission_no, $keep, true));
            $moving = $move === self::STAY ? collect() : $students->reject(fn (Student $s) => in_array($s->admission_no, $keep, true))->values();

            foreach ($staying as $s) {
                $report['kept'][] = "{$s->admission_no} ".$this->name($s)." stays in {$class->name}";
            }

            $report['classes'][] = [
                'class' => $class->name,
                'to' => match ($move) {
                    self::GRADUATE => 'Graduate',
                    self::STAY => 'Stay',
                    default => $classes[(int) $move]->name,
                },
                'students' => $moving->count(),
                'staying' => $move === self::STAY ? $students->count() : $staying->count(),
            ];

            if ($move === self::GRADUATE) {
                $report['graduated'] += $moving->count();
            } elseif ($move !== self::STAY) {
                $report['moved'] += $moving->count();
            }

            $plan[] = [$class, $move, $moving];
        }

        if (! $save || $report['problems'] !== []) {
            return $report;
        }

        $record = ['school_id' => $this->school->id, 'session_id' => $to->id, 'session' => $to->name, 'made_at' => now()->toIso8601String(), 'user_id' => $userId, 'students' => [], 'enrollments' => [], 'report' => $report];

        DB::transaction(function () use ($plan, $to, $classes, &$record) {
            $rolls = [];
            foreach ($plan as [$class, $move, $moving]) {
                foreach ($moving as $student) {
                    $record['students'][] = [
                        'id' => $student->id,
                        'class_id' => $student->class_id,
                        'academic_session_id' => $student->academic_session_id,
                        'status' => $student->status,
                    ];

                    if ($move === self::GRADUATE) {
                        $student->status = 'graduated';
                        $student->saveQuietly();
                        continue;
                    }

                    $target = $classes[(int) $move];
                    $student->class_id = $target->id;
                    $student->academic_session_id = $to->id;
                    $student->saveQuietly();

                    $exists = Enrollment::withoutGlobalScope('school')
                        ->where('student_id', $student->id)->where('class_id', $target->id)->where('academic_session_id', $to->id)
                        ->exists();
                    if (! $exists) {
                        $rolls[$target->id] ??= Enrollment::withoutGlobalScope('school')->where('class_id', $target->id)->where('academic_session_id', $to->id)->count();
                        $rolls[$target->id]++;
                        $enrollment = Enrollment::withoutGlobalScope('school')->create([
                            'school_id' => $this->school->id,
                            'student_id' => $student->id,
                            'class_id' => $target->id,
                            'academic_session_id' => $to->id,
                            'roll_no' => $this->rollPrefix($target).'-'.str_pad((string) $rolls[$target->id], 3, '0', STR_PAD_LEFT),
                            'status' => 'active',
                            'remarks' => "Moved up from {$class->name}",
                        ]);
                        $record['enrollments'][] = $enrollment->id;
                    }
                }
            }
        });

        Storage::disk('local')->put($this->path($to), json_encode($record, JSON_PRETTY_PRINT));

        return $report;
    }

    /** The last run that has not been undone, newest first: what the page offers to undo. */
    public function last(): ?array
    {
        $files = collect(Storage::disk('local')->files(self::FOLDER))
            ->filter(fn ($f) => Str::startsWith(basename($f), "school-{$this->school->id}-session-") && Str::endsWith($f, '.json') && ! Str::endsWith($f, '.undone.json'))
            ->map(fn ($f) => json_decode(Storage::disk('local')->get($f), true))
            ->filter()
            ->sortByDesc('made_at');

        return $files->first();
    }

    /** Puts every student of the last run back as they were and removes the enrollments it made. */
    public function undo(): ?array
    {
        $last = $this->last();
        if (! $last) {
            return null;
        }

        DB::transaction(function () use ($last) {
            foreach ($last['students'] as $before) {
                Student::withoutGlobalScope('school')->where('school_id', $this->school->id)->whereKey($before['id'])
                    ->update([
                        'class_id' => $before['class_id'],
                        'academic_session_id' => $before['academic_session_id'],
                        'status' => $before['status'],
                    ]);
            }
            Enrollment::withoutGlobalScope('school')->where('school_id', $this->school->id)->whereIn('id', $last['enrollments'] ?: [0])->delete();
        });

        $session = AcademicSession::withoutGlobalScope('school')->find($last['session_id']);
        $path = $session ? $this->path($session) : self::FOLDER."/school-{$this->school->id}-session-{$last['session_id']}.json";
        Storage::disk('local')->move($path, Str::replaceLast('.json', '-'.now()->format('Ymd-His').'.undone.json', $path));

        return $last;
    }

    private function pending(AcademicSession $to): bool
    {
        return Storage::disk('local')->exists($this->path($to));
    }

    private function path(AcademicSession $to): string
    {
        return self::FOLDER."/school-{$this->school->id}-session-{$to->id}.json";
    }

    private function rollPrefix(SchoolClass $class): string
    {
        return 'F'.$class->level.($class->section ? Str::upper(Str::substr($class->section, 0, 1)) : '');
    }

    private function name(Student $student): string
    {
        return trim(implode(' ', array_filter([$student->first_name, $student->middle_name, $student->last_name])));
    }
}
