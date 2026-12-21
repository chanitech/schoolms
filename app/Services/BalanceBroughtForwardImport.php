<?php

namespace App\Services;

use App\Models\School;
use App\Models\Student;
use App\Models\StudentBill;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Loads the year-end balances (the accountant's "madeni" sheet, prepared as
 * one row per student) into ShulePRO.
 *
 * Columns, in a first header row, in any order and letter case:
 *   admission_no   ShulePRO admission number (required)
 *   balance        closing balance: positive = the student owes the school,
 *                  negative = credit (paid in advance), 0 = paid up (required)
 *   account_code   the student's code in the accounting system (optional)
 *   phones         parent phone numbers, separated by / , or ; (optional)
 *   name           only shown back in the report, to help spot mistakes
 *
 * Each student gets one "brought forward" bill for the year (see FeeAccount),
 * the accounting code and the phones that may open their fees on the website.
 * Importing the same file again replaces the totals; it never adds twice.
 */
class BalanceBroughtForwardImport
{
    /** @return array<int, array<string, string>> rows keyed by lower-case header */
    public static function readFile(string $path, ?string $extension = null): array
    {
        $type = ['csv' => 'Csv', 'txt' => 'Csv', 'xlsx' => 'Xlsx', 'xls' => 'Xls'][strtolower($extension ?? pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        if ($type === null) {
            throw new RuntimeException('Use a CSV or Excel file.');
        }

        $reader = IOFactory::createReader($type);
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), array_shift($sheet) ?? []);
        foreach (['admission_no', 'balance'] as $required) {
            if (! in_array($required, $header, true)) {
                throw new RuntimeException("The first row must name the columns; \"{$required}\" is missing.");
            }
        }

        $rows = [];
        foreach ($sheet as $values) {
            $row = [];
            foreach ($header as $i => $name) {
                if ($name !== '') {
                    $row[$name] = trim((string) ($values[$i] ?? ''));
                }
            }
            if (($row['admission_no'] ?? '') !== '') {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** The year being closed: this year from October (the sheet is made before the new year), otherwise last year. */
    public static function defaultYear(): int
    {
        return now()->month >= 10 ? now()->year : now()->year - 1;
    }

    /** "0719 136 671/0783809127" → ["255719136671", "255783809127"]; numbers with fewer than 9 digits are dropped. */
    public static function phones(?string $text): array
    {
        $out = [];
        foreach (preg_split('/[\/,;]+/', (string) $text) as $part) {
            $key = Student::phoneKey($part);
            if ($key !== null) {
                $out[] = '255'.$key;
            }
        }

        return array_values(array_unique($out));
    }

    public static function amount(string $text): ?float
    {
        $clean = str_replace([',', ' ', 'TZS', 'tzs'], '', $text);
        if (preg_match('/^\((.+)\)$/', $clean, $m)) {   // accounting style (1,000) = -1000
            $clean = '-'.$m[1];
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    /**
     * @return array{students: int, debts: int, credits: int, paid_up: int, debt_total: float, credit_total: float,
     *               not_found: array<int, string>, bad_rows: array<int, string>, other_bills: array<int, string>, saved: bool,
     *               guardians: array<string, mixed>}
     */
    public static function run(School $school, int $year, array $rows, bool $save = true): array
    {
        $report = ['students' => 0, 'debts' => 0, 'credits' => 0, 'paid_up' => 0,
            'debt_total' => 0.0, 'credit_total' => 0.0, 'not_found' => [], 'bad_rows' => [], 'other_bills' => [], 'saved' => $save];

        $work = function () use ($school, $year, $rows, $save, &$report) {
            // The sheet's phone numbers also link each student to a guardian (see GuardianLinker).
            $guardians = new GuardianLinker($school, $save);
            foreach ($rows as $i => $row) {
                $line = $i + 2;   // spreadsheet row number (the header is row 1)
                $label = trim(($row['admission_no'] ?? '').' '.($row['name'] ?? ''));
                $balance = self::amount($row['balance'] ?? '');
                if ($balance === null) {
                    $report['bad_rows'][] = "Row {$line} ({$label}): the balance is not a number.";
                    continue;
                }

                $student = Student::withoutGlobalScope('school')
                    ->where('school_id', $school->id)
                    ->where('admission_no', $row['admission_no'])
                    ->first();
                if (! $student) {
                    $report['not_found'][] = "Row {$line}: {$label}";
                    continue;
                }

                $report['students']++;

                // The sheet's balance already includes last year's fees: a bill
                // still open in ShulePRO would count the same money twice.
                $open = StudentBill::withoutGlobalScope('school')
                    ->where('student_id', $student->id)
                    ->where(fn ($q) => $q->whereNull('carried_from_year')->orWhere('carried_from_year', '!=', $year))
                    ->sum('balance');
                if (abs((float) $open) >= 0.005) {
                    $report['other_bills'][] = "Row {$line} ({$label}): other bills in ShulePRO have a balance of ".number_format((float) $open).'.';
                }

                if ($balance > 0) {
                    $report['debts']++;
                    $report['debt_total'] += $balance;
                } elseif ($balance < 0) {
                    $report['credits']++;
                    $report['credit_total'] += -$balance;
                } else {
                    $report['paid_up']++;
                }

                $phones = self::phones($row['phones'] ?? '');
                $guardians->link($student, $phones, "Row {$line} ({$label})");

                if (! $save) {
                    continue;
                }

                if (($row['account_code'] ?? '') !== '') {
                    $student->account_code = $row['account_code'];
                }
                if ($phones) {
                    $student->billing_phones = array_values(array_unique(array_merge((array) $student->billing_phones, $phones)));
                }
                $student->saveQuietly();

                FeeAccount::setBroughtForward($student, $year, $balance);
                // A credit pays the bills already made (for example next year's).
                FeeAccount::useCredit($student);
            }

            $report['guardians'] = $guardians->report();
        };

        $save ? DB::transaction($work) : $work();

        return $report;
    }
}
