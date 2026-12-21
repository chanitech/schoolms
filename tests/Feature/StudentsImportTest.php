<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Students → Import: the sheet names the class and the guardian's phone
 * instead of database numbers.
 */
class StudentsImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADINGS = ['admission_no', 'first_name', 'middle_name', 'last_name', 'gender', 'date_of_birth', 'class', 'guardian_name', 'guardian_phone', 'guardian_relation', 'academic_session'];

    private School $school;
    private SchoolClass $form1;
    private SchoolClass $form2;
    private AcademicSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        app()->forgetInstance('currentSchool');
        $this->school = School::create(['name' => 'Kitungwa', 'slug' => 'kitungwa', 'subscription_status' => 'active', 'plan' => 'pro']);
        $this->form1 = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 1', 'level' => '1', 'section' => 'A', 'capacity' => 60]);
        $this->form2 = SchoolClass::withoutGlobalScope('school')->create(['school_id' => $this->school->id, 'name' => 'Form 2', 'level' => '2', 'section' => 'A', 'capacity' => 60]);
        $this->session = AcademicSession::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => '2026', 'is_current' => true, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ]);
    }

    private function staff(): User
    {
        config(['tenancy.default_school_id' => $this->school->id]);
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(Role::findOrCreate('secretary', 'web'));
        foreach (['create students', 'view students'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** An .xlsx with the template's columns; every cell is text, as the template keeps them. */
    private function sheet(array $rows, array $headings = self::HEADINGS): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach (array_merge([$headings], $rows) as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                if ($value === null) {
                    continue;
                }
                $cell = $sheet->getCell([$c + 1, $r + 1]);
                is_string($value) ? $cell->setValueExplicit($value, DataType::TYPE_STRING) : $cell->setValue($value);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'students').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function import(UploadedFile $file)
    {
        return $this->actingAs($this->staff())
            ->from(route('students.index'))
            ->post(route('students.import'), ['excel_file' => $file, 'skip_duplicates' => 1]);
    }

    private function student(string $admissionNo): ?Student
    {
        return Student::withoutGlobalScope('school')->where('school_id', $this->school->id)->where('admission_no', $admissionNo)->first();
    }

    public function test_the_message_points_to_bills_made_before_the_students_joined(): void
    {
        $y2027 = AcademicSession::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'name' => '2027', 'is_current' => false, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31',
        ]);
        \App\Models\Bill::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'title' => 'School Fees Term 1', 'amount' => 1380000,
            'class_id' => $this->form2->id, 'academic_session_id' => $y2027->id,
        ]);

        $this->import($this->sheet([
            ['0739', 'BERNADETHA', 'K', 'ITUNDRA', 'female', '2011-03-04', 'Form 2', null, '0767697804', null, '2027'],
        ]))->assertSessionHas('success', 'Imported 1 students. Guardians: 0 linked to an existing guardian with the same number, 1 new.'
            .' Their class already has 1 bill(s) made before they joined (School Fees Term 1, Form 2 2027). Open Finance → Class Bills and press "Give to new students" on each.');

        $this->assertSame($y2027->id, $this->student('0739')->academic_session_id);
    }

    public function test_students_are_saved_with_the_class_name_and_a_new_guardian_from_the_phone(): void
    {
        $this->import($this->sheet([
            ['0739', 'BERNADETHA', 'K', 'ITUNDRA', 'female', '2011-03-04', 'Form 1', null, '+255 767 697 804', null, null],
            ['0744', 'DYNESS', 'FIDELIS', 'JOSEPH', 'F', '15/06/2010', 'form 2', 'Fidelis Joseph Mrema', '0768839770', 'Father', null],
        ]))->assertSessionHas('success', 'Imported 2 students. Guardians: 0 linked to an existing guardian with the same number, 2 new.');

        $bernadetha = $this->student('0739');
        $this->assertSame('K', $bernadetha->middle_name);
        $this->assertSame('female', $bernadetha->gender);
        $this->assertSame('2011-03-04', \Carbon\Carbon::parse($bernadetha->date_of_birth)->toDateString());
        $this->assertSame($this->form1->id, $bernadetha->class_id);
        $this->assertSame($this->session->id, $bernadetha->academic_session_id);
        $this->assertSame('active', $bernadetha->status);
        $guardian = Guardian::withoutGlobalScope('school')->find($bernadetha->guardian_id);
        $this->assertSame(['Mzazi', 'wa Bernadetha Itundra', '0767697804', 'Parent/Guardian'], [$guardian->first_name, $guardian->last_name, $guardian->phone, $guardian->relation_to_student]);

        $dyness = $this->student('0744');
        $this->assertSame('2010-06-15', \Carbon\Carbon::parse($dyness->date_of_birth)->toDateString());
        $this->assertSame($this->form2->id, $dyness->class_id);
        $guardian = Guardian::withoutGlobalScope('school')->find($dyness->guardian_id);
        $this->assertSame(['Fidelis', 'Joseph Mrema', '0768839770', 'Father'], [$guardian->first_name, $guardian->last_name, $guardian->phone, $guardian->relation_to_student]);
    }

    public function test_brothers_and_sisters_share_the_guardian_with_their_number(): void
    {
        $parent = Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'first_name' => 'Mzazi', 'last_name' => 'wa Asha Mussa',
            'relation_to_student' => 'Parent/Guardian', 'phone' => '0713000111',
        ]);

        $this->import($this->sheet([
            ['0801', 'JUMA', null, 'MUSSA', 'male', '2011-01-01', 'Form 1', 'Juma Mussa Senior', '255713000111', 'Father', null],
            ['0802', 'NEEMA', null, 'MUSSA', 'female', '2012-01-01', 'Form 1', null, '0713 000 111', null, null],
            ['0803', 'PETER', null, 'ALLY', 'male', '2011-01-01', 'Form 1', null, '0754000222', null, null],
            ['0804', 'ZAWADI', null, 'ALLY', 'female', '2011-01-01', 'Form 1', null, '0754000222', null, null],
        ]))->assertSessionHas('success');

        $this->assertSame($parent->id, $this->student('0801')->guardian_id);
        $this->assertSame($parent->id, $this->student('0802')->guardian_id);
        $this->assertSame(['Juma', 'Mussa Senior', 'Father'], [$parent->fresh()->first_name, $parent->fresh()->last_name, $parent->fresh()->relation_to_student]);
        $this->assertSame($this->student('0803')->guardian_id, $this->student('0804')->guardian_id);
        $this->assertSame(2, Guardian::withoutGlobalScope('school')->count());
    }

    public function test_rows_with_mistakes_are_listed_and_the_others_saved(): void
    {
        Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => '0001', 'class_id' => $this->form1->id, 'academic_session_id' => null]);

        $response = $this->import($this->sheet([
            ['EXAMPLE-1', 'Asha', 'Juma', 'Mussa', 'female', '2011-05-15', 'Form 1', 'Juma Mussa', '0713000000', 'Father', null],
            ['0739', 'BERNADETHA', 'K', 'ITUNDRA', null, null, 'Form 1', null, '0767697804', null, null],
            ['0740', 'ELLEN', 'JOHN', 'CHACHA', 'female', '2011-02-30', 'Form One', null, '0658014201', null, null],
            ['0001', 'ASHA', null, 'MUSSA', 'female', '2011-01-01', 'Form 1', null, null, null, null],
            ['0741', 'JONSEN', 'NIXON', 'MULAKI', 'M', 40000, 'Form 1', null, null, null, null],
        ]));

        $response->assertSessionHas('warning', fn ($message) => str_contains($message, 'Imported 1 students.')
            && str_contains($message, 'Row 3 (0739): gender must be male or female; date of birth is empty')
            && str_contains($message, 'Row 4 (0740): date of birth "2011-02-30" is not a date (write it as 2011-05-15); there is no class named "Form One"')
            && str_contains($message, 'Skipped duplicate admission_no: 0001'));

        $this->assertNull($this->student('EXAMPLE-1'));
        $this->assertNull($this->student('0739'));
        $this->assertNull($this->student('0740'));
        $this->assertSame('2009-07-06', \Carbon\Carbon::parse($this->student('0741')->date_of_birth)->toDateString());   // an Excel date
        $this->assertNull($this->student('0741')->guardian_id);
    }

    public function test_dates_of_birth_in_the_forms_people_write_them(): void
    {
        $dates = [
            '2011-05-15' => '2011-05-15', '2011/5/15' => '2011-05-15', '15/05/2011' => '2011-05-15',
            '15/5/2011' => '2011-05-15', '5/15/2011' => '2011-05-15', '15-5-2011' => '2011-05-15',
            '15.05.2011' => '2011-05-15', '4/3/2011' => '2011-03-04', '15 May 2011' => '2011-05-15',
            '15 may  2011' => '2011-05-15', 'May 15, 2011' => '2011-05-15', '15-May-2011' => '2011-05-15',
        ];
        $rows = [];
        $n = 100;
        foreach (array_keys($dates) as $written) {
            $rows[] = [(string) ++$n, 'TEST', null, 'STUDENT', 'male', $written, 'Form 1', null, null, null, null];
        }
        $rows[] = ['0200', 'TEST', null, 'STUDENT', 'male', '2011', 'Form 1', null, null, null, null];
        $rows[] = ['0201', 'TEST', null, 'STUDENT', 'male', '2099-01-01', 'Form 1', null, null, null, null];

        $this->import($this->sheet($rows))->assertSessionHas('warning', fn ($message) => str_contains($message, 'Imported 12 students.')
            && str_contains($message, 'Row 14 (0200): date of birth "2011" is not a date')
            && str_contains($message, 'Row 15 (0201): date of birth 2099-01-01 is in the future'));

        $n = 100;
        foreach ($dates as $written => $expected) {
            $this->assertSame($expected, \Carbon\Carbon::parse($this->student((string) ++$n)->date_of_birth)->toDateString(), $written);
        }
    }

    public function test_the_older_id_columns_still_work(): void
    {
        $guardian = Guardian::withoutGlobalScope('school')->create([
            'school_id' => $this->school->id, 'first_name' => 'Rehema', 'last_name' => 'Ally', 'relation_to_student' => 'Mother', 'phone' => '0789000333',
        ]);

        $this->import($this->sheet(
            [['0901', 'HAMISI', 'ALLY', 'male', '2011-01-01', $guardian->id, $this->form2->id, null, $this->session->id]],
            ['admission_no', 'first_name', 'last_name', 'gender', 'date_of_birth', 'guardian_id', 'class_id', 'dormitory_id', 'academic_session_id'],
        ))->assertSessionHas('success', 'Imported 1 students.');

        $student = $this->student('0901');
        $this->assertSame([$guardian->id, $this->form2->id, $this->session->id], [$student->guardian_id, $student->class_id, $student->academic_session_id]);
    }

    public function test_the_template_has_the_named_columns(): void
    {
        $response = $this->actingAs($this->staff())->get(route('students.download-template'));
        $response->assertOk();

        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame(self::HEADINGS, $sheet->rangeToArray('A1:K1')[0]);
        $this->assertSame('EXAMPLE-1', $sheet->getCell('A2')->getValue());
    }
}
