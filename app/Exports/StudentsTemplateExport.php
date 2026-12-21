<?php

namespace App\Exports;

use App\Imports\StudentsImport;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * The student import sheet (see StudentsImport). Admission numbers, dates and
 * phones are text columns, so Excel keeps 0739 and 0713… as written. The
 * example row is skipped by the import.
 */
class StudentsTemplateExport implements FromArray, WithHeadings, WithColumnFormatting, ShouldAutoSize
{
    public function array(): array
    {
        return [
            [StudentsImport::EXAMPLE_PREFIX.'-1', 'Asha', 'Juma', 'Mussa', 'female', '2011-05-15', 'Form 1', 'Juma Mussa', '0713000000', 'Father', ''],
        ];
    }

    public function headings(): array
    {
        return [
            'admission_no',
            'first_name',
            'middle_name',
            'last_name',
            'gender',
            'date_of_birth',
            'class',
            'guardian_name',
            'guardian_phone',
            'guardian_relation',
            'academic_session',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT,
            'F' => NumberFormat::FORMAT_TEXT,
            'I' => NumberFormat::FORMAT_TEXT,
        ];
    }
}
