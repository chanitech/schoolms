<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\Mark;
use App\Models\Payment;
use App\Models\School;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\StudentBill;
use App\Models\User;
use App\Support\FeeBanks;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Automatic SMS to parents, switched on per school under SMS → Automatic SMS:
 * absence, results published, payment receipt, payment not accepted, fee
 * reminders, an alert to the bank's accountant when a parent records a
 * payment on the school website, and, when the school admits a Form One
 * registration, one SMS to the parent and one to the staff roles chosen
 * (for example the second master or the registrar). Form One bills made on
 * the school website text from here too (the website sends none): the
 * parent when the bill is made, changed by the school or gets a message,
 * and the staff roles and other numbers chosen for each new bill.
 * Fee balances are sent by hand from
 * SMS → Fee Balances. Fee texts are kept to one SMS (160 characters), since
 * the school pays for each one.
 *
 * Every message carries a dedupe key, so one event texts a parent once even
 * if a register is saved twice or an exam is unpublished and published again.
 */
class ParentSms
{
    public const DEFAULTS = [
        'absence'       => false,
        'results'       => false,
        'receipt'       => false,
        'fee_reminder'  => false,
        'not_accepted'  => false,
        'accountant_alert' => false,
        'payment_numbers' => [],        // also told of each website payment: [['phone' => '0713 000 000', 'name' => 'Head of school'], ...]
        'form_one_registered' => false, // a Form One bill made on the school website: the parent
        'form_one_staff' => false,      // ...and the staff in form_one_roles and the people in form_one_numbers
        'form_one_roles' => ['treasurer'],
        'form_one_numbers' => [],       // [['phone' => '0713 000 000', 'name' => 'Head of school'], ...]: no staff account needed
        'form_one_changed' => false,    // the school changed a Form One bill (first term / whole year): the parent
        'form_one_message' => false,    // staff wrote a message on the website's Form One bill: the parent
        'extras_staff' => false,        // a continuing student's bill filled in on the website: the staff in extras_roles and the people in extras_numbers
        'extras_roles' => null,         // null (never saved): the same as form_one_roles
        'extras_numbers' => null,       // null (never saved): the same as form_one_numbers
        'extras_parent' => false,       // ...and the parent who chose them
        'admitted'      => false,  // a Form One registration admitted: the parent
        'admitted_staff' => false, // ...and the staff in admitted_roles
        'admitted_roles' => [],
        'weekly_summary' => false, // once a week: the year's fees summary to the staff in summary_roles (WeeklyFeesSummary)
        'summary_roles' => ['treasurer', 'accountant'],
        'summary_day' => 1,        // 1 = Monday ... 7 = Sunday
        'summary_hour' => 7,       // from 07:00
        'cleared_parent' => false, // a student cleared to report: the parent, once per year (tellCleared)
        'cleared_staff' => false,  // once a week: students cleared to report, to the staff in cleared_roles (ClearedToReportSms)
        'cleared_roles' => [],
        'cleared_day' => 1,        // 1 = Monday ... 7 = Sunday
        'cleared_hour' => 7,       // from 07:00
        'language'      => 'sw',
        'reminder_days' => 3,
        'signature'     => null,
        'sender_id'     => null,   // empty: the server's BEEM_SENDER_ID
        'pay_info'      => null,   // the payment line of the fee balance SMS
    ];

    /** One SMS: longer texts are charged as two or more. */
    public const SMS_LENGTH = 160;

    public const TEMPLATES = [
        'sw' => [
            'absence'      => 'Mpendwa {guardian}, {student} ({class}) hakuhudhuria shule leo {date}. Tafadhali wasiliana nasi. Asante. {school}',
            'absence_short' => 'Mpendwa mzazi, {student} hakuhudhuria shule leo {date}. Tafadhali wasiliana nasi. {school}',
            'results'      => 'Mpendwa mzazi, matokeo ya {exam} yametoka. Karibu uyaone kwenye programu ya ShulePRO. Asante. {school}',
            'results_short' => 'Mpendwa mzazi, matokeo ya {exam} yametoka; yaone kwenye ShulePRO. {school}',
            'receipt'      => 'Mpendwa mzazi, tumepokea TZS {amount} ya {bill} kwa {student}. Salio ni TZS {balance}. Risiti #{receipt}. Asante sana. {school}',
            'receipt_short' => 'Tumepokea TZS {amount} ya {bill} kwa {student}. Salio TZS {balance}. Risiti #{receipt}. Asante. {school}',
            'receipt_form_one' => 'Tumepokea TZS {amount} kwa {student}. Ada ya Kidato cha Kwanza imekamilika; karibu kuripoti shuleni Januari {year}. Risiti #{receipt}. {school}',
            'receipt_form_one_short' => 'Tumepokea TZS {amount} kwa {student}. Ada ya Kidato cha Kwanza imekamilika; karibu shuleni Januari {year}. Asante. {school}',
            'fee_reminder' => 'Mpendwa mzazi, tunakukumbusha kwa heshima: salio la {bill} ya {student} ni TZS {balance}, mwisho {due}. Asante. {school}',
            'fee_reminder_short' => 'Mpendwa mzazi, kumbukumbu: salio la {bill} ya {student} ni TZS {balance}, mwisho {due}. Asante. {school}',
            'fee_due'      => 'Mpendwa mzazi, leo ni siku ya mwisho ya kulipa {bill} ya {student}. Salio ni TZS {balance}. Asante kwa ushirikiano. {school}',
            'fee_due_short' => 'Mpendwa mzazi, leo ni mwisho wa kulipa {bill} ya {student}. Salio TZS {balance}. Asante. {school}',
            'not_accepted' => 'Mpendwa mzazi, samahani: malipo ya TZS {amount} ya {student} (kumb. {reference}) hayajakubaliwa. {reason} {school}',
            'not_accepted_short' => 'Samahani, malipo ya TZS {amount} ya {student} (kumb. {reference}) hayajakubaliwa. {reason} {school}',
            'reason'       => 'Sababu: {note}.',
            'reason_call'  => 'Tafadhali wasiliana na mhasibu {phone}.',
            'reason_none'  => 'Tafadhali wasiliana na mhasibu wa shule.',
            'accountant_alert' => 'Malipo mapya ya tovuti: TZS {amount}, {student} ({adm}), {bank}, kumb. {reference}. Yahakiki kwenye ShulePRO.',
            'form_one_registered' => 'Mpendwa mzazi, bili ya Kidato cha Kwanza ya {student} iko tayari. Jumla TZS {total}. {view} Asante. {school}',
            'form_one_registered_short' => 'Mpendwa mzazi, bili ya Kidato cha Kwanza ya {student} iko tayari. Jumla TZS {total}. {view} {school}',
            'form_one_view' => 'Tazama na ulipe: {link}',
            'form_one_view_short' => 'Tazama: {link}',
            'form_one_changed' => 'Mpendwa mzazi, bili ya Kidato cha Kwanza ya {student} imebadilishwa. Jumla mpya TZS {total}, salio TZS {balance}. {view} {school}',
            'form_one_changed_short' => 'Mpendwa mzazi, bili ya {student} imebadilishwa. Jumla mpya TZS {total}, salio TZS {balance}. {view} {school}',
            'form_one_message' => '{message} {view} {school}',
            'form_one_message_view' => 'Bili: {link}',
            'form_one_message_notice' => 'Mpendwa mzazi, tumekutumia ujumbe kuhusu bili ya Kidato cha Kwanza ya {student}. Tafadhali usome: {link} {school}',
            'form_one_staff' => 'Usajili mpya wa Kidato cha Kwanza: {student} ({ref}), bili TZS {total}. Kidato cha Kwanza {year}: {count} wamesajiliwa.',
            'form_one_staff_short' => 'Usajili mpya Kidato cha Kwanza: {student} ({ref}), TZS {total}. Waliosajiliwa {year}: {count}.',
            'extras_staff' => 'Bili mpya kutoka tovuti: {student} ({adm}, {class}): {items}. Jumla TZS {total}.',
            'extras_staff_short' => 'Bili mpya: {student} ({adm}): {items}.',
            'extras_staff_tiny' => 'Bili mpya kutoka tovuti: {student} ({adm}, {class}). Jumla TZS {total}.',
            'extras_staff_changed' => 'Bili imebadilishwa kwenye tovuti: {student} ({adm}, {class}): {items}. Jumla TZS {total}.',
            'extras_staff_changed_short' => 'Bili imebadilishwa: {student} ({adm}): {items}.',
            'extras_staff_changed_tiny' => 'Bili imebadilishwa kwenye tovuti: {student} ({adm}, {class}). Jumla TZS {total}.',
            'extras_fees_term1' => 'ada muhula wa kwanza TZS {amount}',
            'extras_fees_annual' => 'ada mwaka mzima TZS {amount}',
            'extras_bus' => 'basi TZS {amount}',
            'extras_shop' => 'duka TZS {amount}',
            'extras_pocket' => 'pesa ya matumizi TZS {amount}',
            'extras_credit' => 'ziada ya {from} -TZS {amount}',
            'extras_debt' => 'deni la {from} TZS {amount}',
            'extras_parent' => 'Mpendwa mzazi, bili ya {year} ya {student} iko tayari: {items}. Jumla TZS {total}. {view} Asante. {school}',
            'extras_parent_short' => 'Mpendwa mzazi, bili ya {year} ya {student} iko tayari. Jumla TZS {total}. {view} Asante. {school}',
            'extras_parent_changed' => 'Mpendwa mzazi, bili ya {year} ya {student} imebadilishwa: {items}. Jumla TZS {total}. {view} Asante. {school}',
            'extras_parent_changed_short' => 'Mpendwa mzazi, bili ya {year} ya {student} imebadilishwa. Jumla mpya TZS {total}. {view} Asante. {school}',
            // When the whole list does not fit: the credit (or debt) from the year before is still named.
            'extras_parent_note' => 'Mpendwa mzazi, bili ya {year} ya {student} iko tayari. {note} Jumla TZS {total}. {view} Asante. {school}',
            'extras_parent_changed_note' => 'Mpendwa mzazi, bili ya {year} ya {student} imebadilishwa. {note} Jumla mpya TZS {total}. {view} Asante. {school}',
            'extras_note_credit' => 'Ziada ya {from} TZS {amount} imekatwa.',
            'extras_note_debt' => 'Deni la {from} TZS {amount} limeongezwa.',
            'admitted'     => 'Mpendwa mzazi, hongera! {student} amepokelewa rasmi {class}, namba ya usajili {adm}. Karibu sana {school}!',
            'admitted_short' => 'Hongera! {student} amepokelewa {class}, namba ya usajili {adm}. Karibu {school}!',
            'admitted_staff' => 'Mwanafunzi mpya: {student} ({adm}) amepokelewa {class} na {by}. Kidato cha Kwanza {year}: {admitted} kati ya {total} wamepokelewa.',
            'admitted_staff_short' => 'Mwanafunzi mpya: {student} ({adm}) amepokelewa {class}. Kidato cha Kwanza {year}: {admitted}/{total} wamepokelewa.',
            'admitted_staff_auto' => 'Mwanafunzi mpya: {student} ({adm}) amepokelewa {class} baada ya kulipa muhula wa kwanza. Kidato cha Kwanza {year}: {admitted}/{total}.',
            'receipt_cleared' => 'Mpendwa mzazi, tumepokea TZS {amount} kwa {student}. Ada ya muhula wa kwanza {year} imekamilika; anakaribishwa kuripoti {class}. Risiti #{receipt}. {school}',
            'receipt_cleared_short' => 'Tumepokea TZS {amount} kwa {student}. Muhula wa kwanza {year} umelipwa; anakaribishwa kuripoti shuleni. Asante. {school}',
            'cleared'      => 'Mpendwa mzazi, ada ya muhula wa kwanza {year} ya {student} imekamilika. Anakaribishwa kuripoti {class}. Asante sana. {school}',
            'cleared_short' => 'Mpendwa mzazi, muhula wa kwanza {year} wa {student} umelipwa; anakaribishwa kuripoti shuleni. Asante. {school}',
            'balance'      => 'Mpendwa mzazi, salio la ada ya {student} ({class}) ni TZS {balance}. {pay} Asante. {school}',
            'balance_short' => 'Mpendwa mzazi, salio la ada ya {student} ni TZS {balance}. {pay} {school}',
        ],
        'en' => [
            'absence'      => 'Dear {guardian}, {student} ({class}) was absent from school today, {date}. Kindly get in touch with us. Thank you. {school}',
            'absence_short' => 'Dear parent, {student} was absent from school today, {date}. Kindly contact us. {school}',
            'results'      => 'Dear parent, the {exam} results are out. You are welcome to view them in the ShulePRO app. Thank you. {school}',
            'results_short' => 'Dear parent, the {exam} results are out; please view them in ShulePRO. {school}',
            'receipt'      => 'Dear parent, we have received TZS {amount} for {student}\'s {bill}. Balance: TZS {balance}. Receipt #{receipt}. Thank you. {school}',
            'receipt_short' => 'Received TZS {amount} for {student}\'s {bill}. Balance: TZS {balance}. Receipt #{receipt}. Thank you. {school}',
            'receipt_form_one' => 'We have received TZS {amount} for {student}. The Form One bill is fully paid; welcome to school in January {year}. Receipt #{receipt}. {school}',
            'receipt_form_one_short' => 'Received TZS {amount} for {student}. Form One bill fully paid; welcome to school in January {year}. Thank you. {school}',
            'fee_reminder' => 'Dear parent, a kind reminder: {student}\'s {bill} balance of TZS {balance} is due on {due}. Thank you. {school}',
            'fee_reminder_short' => 'Dear parent, reminder: {student}\'s {bill} balance TZS {balance} is due {due}. Thank you. {school}',
            'fee_due'      => 'Dear parent, today is the last day to pay {student}\'s {bill}. Balance: TZS {balance}. Thank you for your cooperation. {school}',
            'fee_due_short' => 'Dear parent, today is the last day to pay {student}\'s {bill}. Balance: TZS {balance}. Thank you. {school}',
            'not_accepted' => 'Dear parent, we are sorry: the payment of TZS {amount} for {student} (ref. {reference}) could not be accepted. {reason} {school}',
            'not_accepted_short' => 'Sorry, the payment of TZS {amount} for {student} (ref. {reference}) was not accepted. {reason} {school}',
            'reason'       => 'Reason: {note}.',
            'reason_call'  => 'Kindly call the accountant on {phone}.',
            'reason_none'  => 'Kindly contact the school accountant.',
            'accountant_alert' => 'New website payment: TZS {amount}, {student} ({adm}), {bank}, ref. {reference}. Please verify it in ShulePRO.',
            'form_one_registered' => 'Dear parent, the Form One bill for {student} is ready. Total TZS {total}. {view} Thank you. {school}',
            'form_one_registered_short' => 'Dear parent, the Form One bill for {student} is ready. Total TZS {total}. {view} {school}',
            'form_one_view' => 'View and pay at {link}',
            'form_one_view_short' => 'View: {link}',
            'form_one_changed' => 'Dear parent, the Form One bill for {student} has changed. New total TZS {total}, balance TZS {balance}. {view} {school}',
            'form_one_changed_short' => 'Dear parent, the bill for {student} has changed. New total TZS {total}, balance TZS {balance}. {view} {school}',
            'form_one_message' => '{message} {view} {school}',
            'form_one_message_view' => 'Bill: {link}',
            'form_one_message_notice' => 'Dear parent, we have sent you a message about the Form One bill for {student}. Kindly read it at {link} {school}',
            'form_one_staff' => 'New Form One registration: {student} ({ref}), bill TZS {total}. Form One {year}: {count} registered.',
            'form_one_staff_short' => 'New Form One registration: {student} ({ref}), TZS {total}. Registered for {year}: {count}.',
            'extras_staff' => 'New bill from the website: {student} ({adm}, {class}): {items}. Total TZS {total}.',
            'extras_staff_short' => 'New bill: {student} ({adm}): {items}.',
            'extras_staff_tiny' => 'New bill from the website: {student} ({adm}, {class}). Total TZS {total}.',
            'extras_staff_changed' => 'Bill changed on the website: {student} ({adm}, {class}): {items}. Total TZS {total}.',
            'extras_staff_changed_short' => 'Bill changed: {student} ({adm}): {items}.',
            'extras_staff_changed_tiny' => 'Bill changed on the website: {student} ({adm}, {class}). Total TZS {total}.',
            'extras_fees_term1' => 'fees first term TZS {amount}',
            'extras_fees_annual' => 'fees whole year TZS {amount}',
            'extras_bus' => 'bus TZS {amount}',
            'extras_shop' => 'shop TZS {amount}',
            'extras_pocket' => 'pocket money TZS {amount}',
            'extras_credit' => 'credit from {from} -TZS {amount}',
            'extras_debt' => 'balance from {from} TZS {amount}',
            'extras_parent' => 'Dear parent, the {year} bill for {student} is ready: {items}. Total TZS {total}. {view} Thank you. {school}',
            'extras_parent_short' => 'Dear parent, the {year} bill for {student} is ready. Total TZS {total}. {view} Thank you. {school}',
            'extras_parent_changed' => 'Dear parent, the {year} bill for {student} has changed: {items}. Total TZS {total}. {view} Thank you. {school}',
            'extras_parent_changed_short' => 'Dear parent, the {year} bill for {student} has changed. New total TZS {total}. {view} Thank you. {school}',
            'extras_parent_note' => 'Dear parent, the {year} bill for {student} is ready. {note} Total TZS {total}. {view} Thank you. {school}',
            'extras_parent_changed_note' => 'Dear parent, the {year} bill for {student} has changed. {note} New total TZS {total}. {view} Thank you. {school}',
            'extras_note_credit' => 'Your {from} credit of TZS {amount} is deducted.',
            'extras_note_debt' => 'The {from} balance of TZS {amount} is added.',
            'admitted'     => 'Dear parent, congratulations! {student} has been admitted to {class}, admission number {adm}. Welcome to {school}!',
            'admitted_short' => 'Congratulations! {student} is admitted to {class}, admission number {adm}. Welcome to {school}!',
            'admitted_staff' => 'New student: {student} ({adm}) admitted to {class} by {by}. Form One {year}: {admitted} of {total} admitted.',
            'admitted_staff_short' => 'New student: {student} ({adm}) admitted to {class}. Form One {year}: {admitted}/{total} admitted.',
            'admitted_staff_auto' => 'New student: {student} ({adm}) admitted to {class} after paying the first term. Form One {year}: {admitted}/{total}.',
            'receipt_cleared' => 'Received TZS {amount} for {student}. First term {year} fees are complete: welcome to report to {class}. Receipt #{receipt}. {school}',
            'receipt_cleared_short' => 'Received TZS {amount} for {student}. First term {year} fees complete: welcome to report to school. Thank you. {school}',
            'cleared'      => 'Dear parent, the first term {year} fees for {student} are complete. Welcome to report to {class}. Thank you. {school}',
            'cleared_short' => 'Dear parent, first term {year} fees for {student} are complete: welcome to report to school. {school}',
            'balance'      => 'Dear parent, the fee balance of {student} ({class}) is TZS {balance}. {pay} Thank you. {school}',
            'balance_short' => 'Dear parent, the fee balance of {student} is TZS {balance}. {pay} {school}',
        ],
    ];

    public function __construct(private SmsService $sms) {}

    public static function settings(School $school): array
    {
        return array_merge(self::DEFAULTS, $school->sms_settings ?? []);
    }

    /** Whether a message is switched on for this school (default: the open school). */
    public static function enabled(string $key, ?School $school = null): bool
    {
        $school ??= app()->bound('currentSchool') ? app('currentSchool') : null;

        return $school && ! empty(self::settings($school)[$key]);
    }

    public static function render(string $template, array $vars): string
    {
        $text = strtr($template, collect($vars)->mapWithKeys(fn ($v, $k) => ['{' . $k . '}' => (string) $v])->all());

        // An empty part (no payment line, no reason) leaves two spaces.
        return trim(preg_replace('/ {2,}/', ' ', $text));
    }

    /**
     * Characters outside the GSM alphabet (curly quotes, long dashes) make
     * the whole text Unicode, where one SMS holds only 70 characters.
     */
    public static function clean(?string $text): string
    {
        return trim(strtr((string) $text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00A0}" => ' ',
        ]));
    }

    /** The first text that fits in one SMS, else the shortest one offered. */
    public static function fit(array $variants): string
    {
        foreach ($variants as $text) {
            if (mb_strlen($text) <= self::SMS_LENGTH) return $text;
        }

        return collect($variants)->sortBy(fn ($t) => mb_strlen($t))->first();
    }

    /** Sample messages for the settings page, using made-up names. */
    public static function previews(School $school, array $settings): array
    {
        $sig = self::signature($school, $settings);
        $t = self::TEMPLATES[$settings['language']] ?? self::TEMPLATES['sw'];
        $common = ['school' => $sig, 'guardian' => 'Amina', 'student' => 'Juma Hassan', 'class' => 'Form II A'];

        return [
            'absence'      => self::render($t['absence'], $common + ['date' => now()->format('d/m/Y')]),
            'results'      => self::render($t['results'], $common + ['exam' => 'Terminal Examination Term II']),
            'receipt'      => self::render($t['receipt'], $common + ['amount' => '380,000', 'bill' => 'School Fees - Term II', 'balance' => '0', 'receipt' => '00123']),
            'fee_reminder' => self::render($t['fee_reminder'], $common + ['bill' => 'School Fees - Term II', 'balance' => '150,000', 'due' => now()->addDays((int) $settings['reminder_days'])->format('d/m/Y')]),
            'fee_due'      => self::render($t['fee_due'], $common + ['bill' => 'School Fees - Term II', 'balance' => '150,000']),
            'not_accepted' => self::render($t['not_accepted'], $common + ['amount' => '500,000', 'reference' => 'NMB7781234',
                'reason' => self::render($t['reason'], ['note' => $settings['language'] === 'en' ? 'not found in the bank statement' : 'hayajaonekana benki'])]),
            'accountant_alert' => self::render($t['accountant_alert'], $common + ['amount' => '500,000', 'adm' => '0123', 'bank' => 'NMB Bank', 'reference' => 'NMB7781234']),
            'form_one_registered' => self::formOnePreview($school, $settings, 'form_one_registered'),
            'form_one_staff' => self::fit([
                self::render($t['form_one_staff'], ['ref' => 'KASS-F1-2027-0042', 'total' => '1,705,000', 'year' => now()->addYear()->year, 'count' => 42] + $common),
                self::render($t['form_one_staff_short'], ['ref' => 'KASS-F1-2027-0042', 'total' => '1,705,000', 'year' => now()->addYear()->year, 'count' => 42] + $common),
            ]),
            'extras_staff' => self::extrasText($t, 'extras_staff', ['fees_term1' => 1190000, 'bus' => 136000, 'shop' => 75000],
                ['student' => 'Neema Kisaka', 'first' => 'Neema', 'adm' => '0231', 'class' => 'Form 2', 'year' => FirstTermClearance::year($school) ?? now()->year]),
            'extras_parent' => self::extrasParentText($t, 'extras_parent', ['fees_term1' => 1190000, 'bus' => 136000, 'shop' => 75000],
                ['student' => 'Neema Kisaka', 'first' => 'Neema', 'school' => $sig, 'year' => FirstTermClearance::year($school) ?? now()->year], Cache::get(self::EXTRAS_LINK_CACHE.$school->id)),
            'form_one_changed' => self::formOnePreview($school, $settings, 'form_one_changed'),
            'form_one_message' => self::formOnePreview($school, $settings, 'form_one_message'),
            'admitted'     => self::render($t['admitted'], ['class' => 'Form I A', 'adm' => 'KASS/2027/0001'] + $common),
            'cleared_parent' => self::fit([self::render($t['cleared'], ['year' => FirstTermClearance::year($school) ?? now()->year] + $common),
                self::render($t['cleared_short'], ['year' => FirstTermClearance::year($school) ?? now()->year] + $common)]),
            'admitted_staff' => self::render($t['admitted_staff'], ['class' => 'Form I A', 'adm' => 'KASS/2027/0001', 'by' => 'Neema Mushi', 'year' => now()->addYear()->year, 'admitted' => 57, 'total' => 300] + $common),
            'balance'      => self::render($t['balance'], $common + ['balance' => '1,185,000', 'pay' => self::clean($settings['pay_info'] ?? '')]),
        ];
    }

    /** "First Last", without middle names, to keep texts short. */
    private static function shortName($person): string
    {
        return trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));
    }

    /**
     * A staff member's phone: the one on their staff record (Staff → Edit,
     * where the school keeps it up to date), else their account's. The
     * account's number was read first before: a number corrected on Edit
     * Staff kept going to the old one left on the account.
     */
    public static function staffPhone(?User $user): ?string
    {
        if (! $user) return null;

        $staffPhone = $user->relationLoaded('staff') ? $user->staff?->phone : $user->staff()->value('phone');

        return self::firstPhone($staffPhone) ?? self::firstPhone($user->phone);
    }

    /**
     * The first valid mobile number in a phone field, which may hold more
     * than one ("0713 000 000 / 0754 000 000"); null when none is valid
     * (empty, a landline, a number cut short).
     */
    public static function firstPhone(?string $field): ?string
    {
        $field = trim((string) $field);
        if ($field === '') return null;

        $sms = app(SmsService::class);
        if ($sms->normalizePhone($field)) return $field;

        foreach (preg_split('#\s*(?:[/,;|&]|\bor\b|\bau\b)\s*#i', $field) as $part) {
            if ($sms->normalizePhone($part)) return trim($part);
        }

        return null;
    }

    /**
     * Calls from the website's API have no school opened: open this one while
     * the texts are sent, so the log rows belong to it.
     */
    private function asSchool(School $school, callable $send)
    {
        if (app()->bound('currentSchool')) return $send();

        app()->instance('currentSchool', $school);
        try {
            return $send();
        } finally {
            app()->forgetInstance('currentSchool');
        }
    }

    private static function signature(School $school, array $settings): string
    {
        return trim($settings['signature'] ?: $school->name);
    }

    private function school(): ?School
    {
        return app()->bound('currentSchool') ? app('currentSchool') : null;
    }

    private function alreadySent(string $key): bool
    {
        return SmsLog::where('dedupe_key', $key)->where('status', 'sent')->exists();
    }

    private static function money($amount): string
    {
        return number_format((float) $amount, 0);
    }

    private static function guardianName($guardian): string
    {
        return trim($guardian->first_name ?? '') ?: 'Mzazi';
    }

    /**
     * @param  Collection<int, Student>  $students  students just marked absent
     */
    public function absences(Collection $students, string $date, string $className): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        if (! $s['absence']) return 0;

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $sent = 0;
        foreach ($students as $student) {
            $guardian = $student->loadMissing('guardian')->guardian;
            $key = "absence:{$student->id}:{$date}";
            if (! $guardian?->phone || $this->alreadySent($key)) continue;

            $vars = [
                'guardian' => self::guardianName($guardian),
                'student'  => trim("{$student->first_name} {$student->last_name}"),
                'class'    => $className,
                'date'     => Carbon::parse($date)->format('d/m/Y'),
                'school'   => self::signature($school, $s),
            ];
            $msg = self::fit([self::render($t['absence'], $vars), self::render($t['absence_short'], $vars)]);
            $r = $this->sms->sendSingle($guardian->phone, $msg, 'absence', trim("{$guardian->first_name} {$guardian->last_name}"), $key);
            $sent += $r['sent'];
        }
        return $sent;
    }

    /** One bulk message to the parents of every student who has marks in this exam. */
    public function resultsPublished(Exam $exam): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        $key = "results:{$exam->id}";
        if (! $s['results'] || $this->alreadySent($key)) return 0;

        $studentIds = Mark::where('exam_id', $exam->id)->distinct()->pluck('student_id');
        $recipients = Student::with('guardian')->whereIn('id', $studentIds)->get()
            ->pluck('guardian')->filter(fn ($g) => $g && $g->phone)
            ->unique('phone')
            ->map(fn ($g) => ['phone' => $g->phone, 'name' => trim("{$g->first_name} {$g->last_name}")])
            ->values()->all();
        if (! $recipients) return 0;

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $vars = ['exam' => $exam->name, 'school' => self::signature($school, $s)];
        $msg = self::fit([self::render($t['results'], $vars), self::render($t['results_short'], $vars)]);

        return $this->sms->sendBulk($recipients, $msg, 'results', $key)['sent'];
    }

    /**
     * @param  float|null  $amount  the whole amount when one payment was split over several bills
     */
    public function paymentReceipt(Payment $payment, ?float $amount = null): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        $key = "receipt:{$payment->id}";
        if (! $s['receipt'] || $this->alreadySent($key)) return 0;

        $payment->loadMissing('studentBill.bill', 'student.guardian');
        $guardian = $payment->student?->guardian;
        if (! $guardian?->phone) return 0;

        // Did this payment clear the first term (FirstTermClearance)? Checked
        // first, so the same one SMS can say the student may report.
        $clearance = FirstTermClearance::changedNow($payment->student);
        if ($clearance) {
            $payment->student->refresh()->load('class');
            if ($clearance === 'admitted' && $this->alreadySent("admitted:{$payment->student->id}")) {
                return 0;   // the admission SMS told the parent the class and admission number: one SMS is enough
            }
        }

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $bill = $payment->studentBill?->bill?->title ?? 'ada';
        $balance = $payment->studentBill?->balance ?? 0;
        if ($payment->source === FeeAccount::SOURCE_WEBSITE) {
            // A website payment can be spread over several bills: the parent
            // paid "fees", so quote the whole amount and the student's whole balance.
            $bill = $s['language'] === 'en' ? 'fees' : 'ada';
            $balance = max(0, FeeAccount::summary($payment->student)['totals']['balance']);
        }
        // A Form One registration whose bill is now fully paid: tell the parent
        // the student may report, in the same one SMS.
        $formOne = $payment->student->isRegistration() && $payment->source === FeeAccount::SOURCE_WEBSITE && $balance <= 0;
        $vars = [
            'amount'  => self::money($amount ?? $payment->amount),
            'bill'    => $bill,
            'student' => trim("{$payment->student->first_name} {$payment->student->last_name}"),
            'balance' => self::money($balance),
            'receipt' => str_pad($payment->id, 5, '0', STR_PAD_LEFT),
            'year'    => $payment->student->registration['intake_year'] ?? now()->addYear()->year,
            'school'  => self::signature($school, $s),
        ];
        $clearedYear = $clearance ? (FirstTermClearance::status($payment->student)['year'] ?? null) : null;
        if ($clearedYear && (int) $payment->student->cleared_told_for_year === (int) $clearedYear) {
            $clearance = null;   // the parent was already told this year that the student may report: once is enough
        }
        if ($clearance) {
            $vars['year'] = $clearedYear ?? $vars['year'];
            $vars['class'] = $payment->student->class?->name;
            $msg = self::fit(array_filter([
                $vars['class'] ? self::render($t['receipt_cleared'], $vars) : null,
                self::render($t['receipt_cleared_short'], $vars),
                self::render($t['receipt_cleared_short'], ['student' => trim($payment->student->first_name)] + $vars),
            ]));
        } else {
            $msg = $formOne
                ? self::fit([self::render($t['receipt_form_one'], $vars), self::render($t['receipt_form_one_short'], $vars)])
                : self::fit([self::render($t['receipt'], $vars), self::render($t['receipt_short'], $vars)]);
        }

        $sent = $this->sms->sendSingle($guardian->phone, $msg, 'receipt', trim("{$guardian->first_name} {$guardian->last_name}"), $key)['sent'];
        if ($sent && $clearance && $clearedYear) {
            // The receipt told the parent the student may report: no second SMS for it (tellCleared).
            $payment->student->forceFill(['cleared_told_for_year' => $clearedYear])->saveQuietly();
        }

        return $sent;
    }

    /**
     * Tell the parent, once per year, that the student is cleared to report
     * (FirstTermClearance: the year's first-term fees and any old debt
     * paid). Skipped when the payment receipt already said so.
     */
    public function tellCleared(Student $student, int $year): int
    {
        return $this->clearedOutcome($student->fresh() ?? $student, $year) === 'sent' ? 1 : 0;
    }

    /** @return string 'sent', 'skipped' (nothing to send, now counted as told) or 'failed' (tried again later) */
    private function clearedOutcome(Student $student, int $year): string
    {
        $school = School::find($student->school_id);
        if (! $school || (int) $student->cleared_told_for_year === $year) return 'skipped';
        $s = self::settings($school);
        if (! $s['cleared_parent']) return 'skipped';

        return $this->asSchool($school, function () use ($s, $school, $student, $year) {
            $student->loadMissing('guardian', 'class');
            $guardian = $student->guardian;
            $key = "cleared:{$student->id}:{$year}";
            // No valid number, already texted, a Form One student whose admission SMS told the parent,
            // or a number the SMS service refused five times.
            if (! $this->sms->normalizePhone($guardian?->phone) || $this->alreadySent($key) || $this->alreadySent("admitted:{$student->id}")
                || SmsLog::where('dedupe_key', $key)->where('status', 'failed')->count() >= 5) {
                $student->forceFill(['cleared_told_for_year' => $year])->saveQuietly();

                return 'skipped';
            }

            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $vars = ['student' => self::shortName($student), 'year' => $year, 'class' => $student->class?->name, 'school' => self::signature($school, $s)];
            $sent = $this->sms->sendSingle($guardian->phone, self::fit(array_filter([
                $vars['class'] ? self::render($t['cleared'], $vars) : null,
                self::render($t['cleared_short'], $vars),
                self::render($t['cleared_short'], ['student' => trim($student->first_name)] + $vars),
            ])), 'cleared_parent', self::shortName($guardian), $key)['sent'];
            if (! $sent) {
                return 'failed';
            }
            $student->forceFill(['cleared_told_for_year' => $year])->saveQuietly();

            return 'sent';
        });
    }

    /**
     * A student was just cleared to report: text the parent at once, at the
     * very end of this request. That is after the payment receipt, which
     * says it in the same SMS when it can and then marks the parent told, so
     * nobody gets it twice. Up to 45 seconds of sending (after a "Check now"
     * that clears many at once); the rest goes with tellClearedIfDue.
     */
    public static function tellClearedSoon(int $studentId, int $year): void
    {
        $key = self::class.'.cleared-soon';
        if (! app()->bound($key)) {
            app()->instance($key, new \ArrayObject());
        }
        $waiting = app($key);
        $first = count($waiting) === 0;
        $waiting[$studentId] = $year;
        if (! $first) {
            return;
        }

        // Registered now, it runs after every end-of-request step registered before it, the receipt included.
        app()->terminating(function () use ($waiting) {
            $started = microtime(true);
            $students = $waiting->getArrayCopy();
            $waiting->exchangeArray([]);
            foreach ($students as $id => $year) {
                if (microtime(true) - $started > 45) {
                    break;   // the rest with tellClearedIfDue
                }
                try {
                    $student = Student::withoutGlobalScopes(['school', 'admitted'])->find($id);
                    $student && app(self::class)->tellCleared($student, $year);
                } catch (\Throwable $e) {
                    Log::error('Cleared to report parent SMS failed: '.$e->getMessage(), ['student' => $id, 'exception' => $e]);
                }
            }
        });
    }

    /** Students cleared to report this year whose parent has not been told yet. */
    private static function clearedNotTold(School $school, int $year)
    {
        return Student::withoutGlobalScope('school')->where('school_id', $school->id)->where('status', 'active')
            ->where('cleared_for_year', $year)
            ->where(fn ($q) => $q->whereNull('cleared_told_for_year')->orWhere('cleared_told_for_year', '!=', $year));
    }

    /**
     * Where the parents' "cleared to report" SMS stand, for SMS -> Automatic
     * SMS and sms:cleared-parents: when nothing goes out, it says why.
     *
     * @return array{year:?int, on:bool, configured:bool, marked:int, told:int, waiting:int, no_phone:int, sent:int, failed:int, last_error:?string, last_error_at:mixed}
     */
    public static function clearedReport(School $school): array
    {
        $year = FirstTermClearance::year($school);
        $sms = app(SmsService::class);
        $marked = Student::withoutGlobalScope('school')->where('school_id', $school->id)->where('status', 'active')->where('cleared_for_year', $year ?? 0);
        $waiting = $year ? self::clearedNotTold($school, $year)->with(['guardian' => fn ($q) => $q->withoutGlobalScopes()])->get() : collect();
        $logs = SmsLog::withoutGlobalScope('school')->where('school_id', $school->id)->where('category', 'cleared_parent');
        $lastFailure = (clone $logs)->where('status', '!=', 'sent')->latest('id')->first();

        return [
            'year' => $year,
            'on' => (bool) self::settings($school)['cleared_parent'],
            'configured' => $sms->isConfigured(),
            'marked' => (clone $marked)->count(),
            'told' => (clone $marked)->where('cleared_told_for_year', $year ?? 0)->count(),
            'waiting' => $waiting->count(),
            'no_phone' => $waiting->filter(fn (Student $s) => ! $sms->normalizePhone($s->guardian?->phone))->count(),
            'sent' => (clone $logs)->where('status', 'sent')->count(),
            'failed' => (clone $logs)->where('status', '!=', 'sent')->count(),
            'last_error' => $lastFailure?->error_message,
            'last_error_at' => $lastFailure?->created_at,
        ];
    }

    /**
     * Text every parent still waiting now, with no time limit
     * (sms:cleared-parents over SSH). Stops after five refusals in a row.
     *
     * @param  callable(string):void|null  $report  told of each SMS that failed
     * @return array{sent:int, failed:int, skipped:int}
     */
    public static function tellAllCleared(School $school, ?callable $report = null): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $year = FirstTermClearance::year($school);
        if (! $year) {
            return $result;
        }
        $sms = app(self::class);
        $refusedInARow = 0;
        foreach (self::clearedNotTold($school, $year)->orderBy('cleared_at')->orderBy('id')->pluck('id') as $id) {
            $student = Student::withoutGlobalScopes(['school', 'admitted'])->find($id);
            if (! $student) {
                continue;
            }
            $outcome = $sms->clearedOutcome($student, $year);
            $result[$outcome === 'sent' ? 'sent' : ($outcome === 'failed' ? 'failed' : 'skipped')]++;
            if ($outcome !== 'failed') {
                $refusedInARow = 0;
                continue;
            }
            $error = SmsLog::where('dedupe_key', "cleared:{$student->id}:{$year}")->latest('id')->value('error_message');
            $report && $report(trim("{$student->first_name} {$student->last_name}")." ({$student->admission_no}): ".($error ?: 'not sent'));
            if (++$refusedInARow >= 5) {
                $report && $report('Five refusals in a row: stopped. Fix the reason above and run it again.');
                break;
            }
        }

        return $result;
    }

    /** How many parents are still to be told (SMS -> Automatic SMS). */
    public static function clearedWaiting(School $school): int
    {
        $year = FirstTermClearance::year($school);

        return $year ? self::clearedNotTold($school, $year)->count() : 0;
    }

    /**
     * After a page of the school (SendDueSchoolSms) and every hour: tell the
     * parents still waiting, those cleared before the SMS was switched on
     * included, and any whose SMS failed. A student just cleared is texted
     * at once by tellClearedSoon, so this looks only at students cleared at
     * least 2 minutes ago. Up to 45 seconds of sending per look: every
     * minute while parents are waiting, else every 10 minutes. Three
     * refusals in a row (no credit?) wait an hour.
     *
     * @return int|null SMS sent, null when it was not time to look
     */
    public static function tellClearedIfDue(School $school, ?Carbon $now = null): ?int
    {
        $now ??= now();
        $flag = "cleared-parent-sweep:{$school->id}";
        if (! self::settings($school)['cleared_parent'] || ! app(SmsService::class)->isConfigured() || ! Cache::add($flag, 1, 600)) {
            return null;
        }
        $year = FirstTermClearance::year($school);
        if (! $year) return 0;

        $started = microtime(true);
        $sent = 0;
        $looked = 0;
        $refusedInARow = 0;
        $sms = app(self::class);
        $students = self::clearedNotTold($school, $year)->where('cleared_at', '<=', $now->copy()->subMinutes(2))
            ->orderBy('cleared_at')->orderBy('id')->limit(100)->get();
        foreach ($students as $student) {
            if (microtime(true) - $started > 45) break;   // the rest at the next look
            $looked++;
            $outcome = $sms->clearedOutcome($student, $year);
            if ($outcome === 'failed') {
                if (++$refusedInARow >= 3) {
                    Cache::put($flag, 1, 3600);
                    Log::warning('Cleared to report parent SMS: the SMS service refused three in a row; trying again in an hour', ['school' => $school->id]);

                    return $sent;
                }
                continue;
            }
            $refusedInARow = 0;
            $sent += $outcome === 'sent' ? 1 : 0;
        }
        if ($looked < $students->count() || $students->count() === 100) {
            Cache::put($flag, 1, 60);   // more parents waiting: look again in a minute
        }

        return $sent;
    }

    /**
     * The update that added the parents' SMS marked every student already
     * cleared as told. Students whose parent got no SMS saying so are marked
     * not told again, so their parents are texted too (the school asked for
     * it). Told means a "cleared" SMS, an admission SMS, or a payment receipt
     * that said the student may report.
     *
     * @return int students marked not told
     */
    public static function untellStudentsNotTexted(): int
    {
        $told = DB::table('sms_logs')->where('status', 'sent')
            ->where(fn ($q) => $q->where('dedupe_key', 'like', 'cleared:%')->orWhere('dedupe_key', 'like', 'admitted:%'))
            ->pluck('dedupe_key')->map(fn ($key) => (int) explode(':', $key)[1]);
        $payments = DB::table('sms_logs')->where('status', 'sent')->where('dedupe_key', 'like', 'receipt:%')
            ->where(fn ($q) => $q->where('message', 'like', '%ripoti%')->orWhere('message', 'like', '%report%'))
            ->pluck('dedupe_key')->map(fn ($key) => (int) Str::after($key, 'receipt:'))->filter()->unique();
        foreach ($payments->chunk(500) as $chunk) {
            $told = $told->merge(DB::table('payments')->whereIn('id', $chunk->values())->pluck('student_id'));
        }

        return DB::table('students')->whereNotNull('cleared_told_for_year')
            ->whereNotIn('id', $told->filter()->unique()->values())
            ->update(['cleared_told_for_year' => null]);
    }

    /**
     * A payment a parent recorded on the school website that the bank's
     * accountant did not accept (flagged): the parent is told, with the
     * accountant's reason when one was given.
     */
    public function paymentNotAccepted(Payment $payment, ?string $reason = null): int
    {
        $school = $this->school();
        if (! $school) return 0;
        $s = self::settings($school);
        $key = "not_accepted:{$payment->id}";
        if (! $s['not_accepted'] || $payment->source !== FeeAccount::SOURCE_WEBSITE || $payment->applied || $this->alreadySent($key)) return 0;

        $payment->loadMissing('student.guardian');
        $student = $payment->student;
        $guardian = $student?->guardian;
        // The number the parent gave on the website, else the guardian's.
        $phone = $payment->payer_phone ?: $guardian?->phone;
        if (! $student || ! $phone) return 0;

        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $vars = [
            'amount'    => self::money($payment->amount),
            'student'   => self::shortName($student),
            'reference' => Str::limit(self::clean($payment->reference), 20, ''),
            'school'    => self::signature($school, $s),
        ];
        $accountantPhone = self::staffPhone(User::find($payment->verified_by));
        $fallback = $accountantPhone
            ? self::render($t['reason_call'], ['phone' => $accountantPhone])
            : $t['reason_none'];

        $variants = [];
        $note = rtrim(self::clean($reason), " .!?");
        if ($note !== '') {
            $variants[] = self::render($t['not_accepted'], $vars + ['reason' => self::render($t['reason'], ['note' => $note])]);
            // A long reason is shortened to what one SMS can hold.
            $room = self::SMS_LENGTH - mb_strlen(self::render($t['not_accepted'], $vars + ['reason' => self::render($t['reason'], ['note' => ''])]));
            if ($room >= 15) {
                $variants[] = self::render($t['not_accepted'], $vars + ['reason' => self::render($t['reason'], ['note' => rtrim(mb_substr($note, 0, $room - 3)) . '..'])]);
            }
        }
        $variants[] = self::render($t['not_accepted'], $vars + ['reason' => $fallback]);
        $variants[] = self::render($t['not_accepted'], ['student' => trim($student->first_name)] + $vars + ['reason' => $t['reason_none']]);
        $variants[] = self::render($t['not_accepted_short'], ['student' => trim($student->first_name)] + $vars + ['reason' => $t['reason_none']]);

        return $this->sms->sendSingle($phone, self::fit($variants), 'not_accepted', $guardian ? self::shortName($guardian) : $payment->payer_name, $key)['sent'];
    }

    /**
     * The accountant(s) of the bank a parent says they paid through, with a
     * phone on their account or staff record. When that bank has nobody with
     * a phone, one treasurer gets it.
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    public static function bankAccountants(?string $bank): Collection
    {
        // The open school's own staff only (the school scope also lets platform super admins through).
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;
        $ofSchool = fn ($q) => $q->when($schoolId, fn ($q) => $q->where('users.school_id', $schoolId));
        $people = $bank
            ? User::where('fee_bank', $bank)->tap($ofSchool)->with('staff')->orderBy('users.id')->get()
            : collect();
        $withPhone = fn (Collection $users) => $users
            ->map(fn (User $u) => ['phone' => self::staffPhone($u), 'name' => trim($u->name ?: self::shortName($u))])
            ->filter(fn ($r) => $r['phone'])
            ->unique(fn ($r) => app(SmsService::class)->normalizePhone($r['phone']))->values();

        $found = $withPhone($people);
        if ($found->isEmpty()) {
            $treasurers = User::whereHas('roles', fn ($q) => $q->whereIn('name', ['treasurer', 'chief-accountant']))->tap($ofSchool)->with('staff')->orderBy('users.id')->get();
            $found = $withPhone($treasurers)->take(1);
        }

        return $found;
    }

    /**
     * The school admitted a Form One registration (class and admission
     * number given): one SMS to the parent, and one to each person in the
     * staff roles chosen under SMS → Automatic SMS, except the person who
     * admitted the student. Each is sent once per student.
     *
     * @return array{parent:int, staff:int}
     */
    public function studentAdmitted(Student $student, ?User $by = null): array
    {
        $school = School::find($student->school_id);
        if (! $school) return ['parent' => 0, 'staff' => 0];
        $s = self::settings($school);

        return $this->asSchool($school, function () use ($s, $school, $student, $by) {
            $student->loadMissing('guardian', 'class');
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $vars = [
                'student' => self::shortName($student),
                'class'   => $student->class?->name,
                'adm'     => $student->admission_no,
                'school'  => self::signature($school, $s),
            ];
            $sent = ['parent' => 0, 'staff' => 0];

            $guardian = $student->guardian;
            $key = "admitted:{$student->id}";
            if ($s['admitted'] && $guardian?->phone && ! $this->alreadySent($key)) {
                $sent['parent'] = $this->sms->sendSingle($guardian->phone, self::fit([
                    self::render($t['admitted'], $vars),
                    self::render($t['admitted_short'], $vars),
                    self::render($t['admitted_short'], ['student' => trim($student->first_name)] + $vars),
                ]), 'admitted', self::shortName($guardian), $key)['sent'];
            }

            $key = "admitted_staff:{$student->id}";
            $recipients = $s['admitted_staff'] ? self::admissionStaff((array) $s['admitted_roles'], $by) : collect();
            if ($recipients->isNotEmpty() && ! $this->alreadySent($key)) {
                $year = $student->registration['intake_year'] ?? null;
                $intake = Student::withoutGlobalScope('admitted')->whereNotNull('form_one_reference')
                    ->when($year, fn ($q) => $q->where('registration->intake_year', $year));
                $staffVars = $vars + [
                    'by'       => $by ? trim($by->name ?: self::shortName($by)) : 'ShulePRO',
                    'year'     => $year ?? now()->year,
                    'admitted' => (clone $intake)->where('status', '!=', Student::STATUS_REGISTERED)->count(),
                    'total'    => (clone $intake)->count(),
                ];
                $sent['staff'] = $this->sms->sendBulk($recipients->all(), self::fit([
                    // Admitted by ShulePRO itself once the first term was paid (App\Services\FirstTermClearance).
                    ...($by ? [] : [self::render($t['admitted_staff_auto'], $staffVars)]),
                    self::render($t['admitted_staff'], $staffVars),
                    self::render($t['admitted_staff_short'], $staffVars),
                    self::render($t['admitted_staff_short'], ['student' => trim($student->first_name)] + $staffVars),
                ]), 'admitted_staff', $key)['sent'];
            }

            return $sent;
        });
    }

    /**
     * The staff told about admissions: everyone with one of these roles and
     * a phone, except the person who admitted the student.
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    public static function admissionStaff(array $roles, ?User $except = null): Collection
    {
        $sms = app(SmsService::class);

        return self::roleUsers($roles, $except)
            ->filter(fn ($r) => $r['phone'])
            ->unique(fn ($r) => $sms->normalizePhone($r['phone']))
            ->values();
    }

    /**
     * The parents parent SMS go to, for SMS → Automatic SMS: every active
     * student and every Form One registration with the parent (guardian)
     * and the number texted, those without a valid mobile number first.
     *
     * @return array{students: Collection, form_one: Collection} rows of
     *         ['student', 'ref', 'class', 'parent', 'phone' (null: none valid)]
     */
    public static function parentNumbers(School $school): array
    {
        $bound = app()->bound('currentSchool');
        if (! $bound) app()->instance('currentSchool', $school);
        try {
            $rows = fn ($query) => $query->with(['guardian:id,first_name,last_name,phone', 'class:id,name'])->get()
                ->map(fn (Student $s) => [
                    'student' => self::shortName($s),
                    'ref' => $s->admission_no ?: $s->form_one_reference,
                    'class' => $s->class?->name,
                    'parent' => $s->guardian ? self::shortName($s->guardian) : null,
                    'phone' => self::displayPhone(self::firstPhone($s->guardian?->phone)),
                ])
                ->sortBy(fn ($r) => [$r['phone'] ? 1 : 0, (string) $r['class'], $r['student']])
                ->values();

            return [
                'students' => $rows(Student::query()->where('students.status', 'active')),
                'form_one' => $rows(Student::registrations()),
            ];
        } finally {
            if (! $bound) app()->forgetInstance('currentSchool');
        }
    }

    /** "0713 000 000": a number as staff read it (null stays null). */
    public static function displayPhone(?string $phone): ?string
    {
        if (! $phone) return null;
        $local = \App\Support\PhoneNumber::local($phone) ?? $phone;

        return preg_replace('/^(0\d{3})(\d{3})(\d{3})$/', '$1 $2 $3', $local);
    }

    /**
     * Each bank's accountants (Staff → Edit → Fees bank) for SMS → Automatic
     * SMS: who gets the new website payment alert and on which number, who
     * has no valid number, and whether a treasurer stands in.
     *
     * @return array<string, array{bank:string, told:Collection, no_phone:Collection, stand_in:bool}>
     */
    public static function bankStaff(School $school): array
    {
        $bound = app()->bound('currentSchool');
        if (! $bound) app()->instance('currentSchool', $school);
        try {
            $banks = [];
            foreach (\App\Support\FeeBanks::all() as $code => $name) {
                $accountants = User::where('fee_bank', $code)->where('users.school_id', $school->id)->with('staff')->orderBy('users.id')->get()
                    ->map(fn (User $u) => ['phone' => self::staffPhone($u), 'name' => trim($u->name ?: self::shortName($u))]);
                $banks[$code] = [
                    'bank' => $name,
                    'told' => self::bankAccountants($code),
                    'no_phone' => $accountants->filter(fn ($r) => ! $r['phone'])->pluck('name')->values(),
                    'stand_in' => $accountants->filter(fn ($r) => $r['phone'])->isEmpty(),
                ];
            }

            return $banks;
        } finally {
            if (! $bound) app()->forgetInstance('currentSchool');
        }
    }

    /**
     * Staff in these roles who get no SMS: neither their staff record
     * (Staff → Edit) nor their account has a valid mobile number. Shown on
     * SMS → Automatic SMS so nobody is left out without the school knowing.
     *
     * @return Collection<int, string> names
     */
    public static function staffWithoutPhone(School $school, array $roles): Collection
    {
        $bound = app()->bound('currentSchool');
        if (! $bound) app()->instance('currentSchool', $school);
        try {
            return self::roleUsers($roles)->filter(fn ($r) => ! $r['phone'])->pluck('name')->values();
        } finally {
            if (! $bound) app()->forgetInstance('currentSchool');
        }
    }

    /**
     * Everyone of the open school with one of these roles, with the number
     * they are texted on (null when they have none).
     *
     * @return Collection<int, array{phone:?string, name:string}>
     */
    private static function roleUsers(array $roles, ?User $except = null): Collection
    {
        if ($roles === []) return collect();

        $school = app()->bound('currentSchool') ? app('currentSchool') : null;
        if (! $school) return collect();

        // The school's own staff only (the school scope also lets platform super admins through).
        return User::whereHas('roles', fn ($q) => $q->whereIn('name', $roles))
            ->where('users.school_id', $school->id)
            ->when($except, fn ($q) => $q->where('users.id', '!=', $except->id))
            ->with('staff')->orderBy('users.id')->get()
            ->map(fn (User $u) => ['phone' => self::staffPhone($u), 'name' => trim($u->name ?: self::shortName($u))]);
    }

    /** A parent recorded a payment on the school website: tell the bank's accountant. */
    public function websitePaymentAlert(School $school, Payment $payment): int
    {
        $s = self::settings($school);
        if (! $s['accountant_alert']) return 0;

        return $this->asSchool($school, function () use ($s, $payment) {
            $key = "accountant_alert:{$payment->id}";
            if ($this->alreadySent($key)) return 0;

            // The bank's accountant, and the other people listed (for example the head of school).
            $sms = $this->sms;
            $recipients = self::bankAccountants($payment->bank)
                ->concat(self::people((array) $s['payment_numbers']))
                ->filter(fn ($r) => $sms->normalizePhone($r['phone']))
                ->unique(fn ($r) => $sms->normalizePhone($r['phone']))
                ->values();
            if ($recipients->isEmpty()) return 0;

            $payment->loadMissing('student');
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $vars = [
                'amount'    => self::money($payment->amount),
                'student'   => self::shortName($payment->student),
                'adm'       => $payment->student?->number,
                'bank'      => FeeBanks::name($payment->bank) ?? Str::limit(self::clean($payment->payment_method), 20, ''),
                'reference' => Str::limit(self::clean($payment->reference), 20, ''),
            ];
            $msg = self::fit([
                self::render($t['accountant_alert'], $vars),
                self::render($t['accountant_alert'], ['student' => trim($payment->student?->first_name)] + $vars),
            ]);

            return $this->sms->sendBulk($recipients->all(), $msg, 'accountant_alert', $key)['sent'];
        });
    }

    /**
     * Whether a Form One SMS to the parent can go out, for the website's
     * answer: "queued" (sent right after the answer), "off" (switched off
     * under SMS → Automatic SMS), "not_configured" or "no_phone".
     */
    public static function formOneState(School $school, Student $student, string $key): string
    {
        $student->loadMissing(['guardian' => fn ($q) => $q->withoutGlobalScopes()]);

        return match (true) {
            ! self::enabled($key, $school) => 'off',
            ! app(SmsService::class)->isConfigured() => 'not_configured',
            ! app(SmsService::class)->normalizePhone($student->guardian?->phone) => 'no_phone',
            default => 'queued',
        };
    }

    /**
     * The website saved a new Form One bill: one SMS to the parent with the
     * total and the website's "Find my bill" link, and one to the staff in
     * the roles chosen and the other numbers listed. Each once per bill.
     *
     * @return array{parent:int, staff:int}
     */
    public function formOneRegistered(School $school, Student $student, ?string $link = null): array
    {
        $s = self::settings($school);
        self::rememberFormOneLink($school, $link);

        return $this->asSchool($school, function () use ($s, $school, $student, $link) {
            $student->loadMissing(['guardian' => fn ($q) => $q->withoutGlobalScopes()]);
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $totals = FeeAccount::summary($student)['totals'];
            $sent = ['parent' => 0, 'staff' => 0];

            $key = "form_one_registered:{$student->id}";
            $guardian = $student->guardian;
            if ($s['form_one_registered'] && $guardian?->phone && ! $this->alreadySent($key)) {
                $sent['parent'] = $this->sms->sendSingle($guardian->phone, self::fit(self::formOneVariants($t, 'form_one_registered', [
                    'total' => self::money($totals['billed']),
                    'school' => self::signature($school, $s),
                ], $student, $link)), 'form_one_registered', self::shortName($guardian), $key)['sent'];
            }

            $key = "form_one_staff:{$student->id}";
            $recipients = $s['form_one_staff'] ? self::formOneStaff($school) : collect();
            if ($recipients->isNotEmpty() && ! $this->alreadySent($key)) {
                $year = $student->registration['intake_year'] ?? now()->year;
                $vars = [
                    'ref' => $student->form_one_reference,
                    'total' => self::money($totals['billed']),
                    'year' => $year,
                    'count' => Student::withoutGlobalScope('admitted')->whereNotNull('form_one_reference')
                        ->where('registration->intake_year', $year)->count(),
                ];
                $sent['staff'] = $this->sms->sendBulk($recipients->all(), self::fit([
                    self::render($t['form_one_staff'], ['student' => self::shortName($student)] + $vars),
                    self::render($t['form_one_staff_short'], ['student' => self::shortName($student)] + $vars),
                    self::render($t['form_one_staff_short'], ['student' => trim($student->first_name)] + $vars),
                ]), 'form_one_staff', $key)['sent'];
            }

            return $sent;
        });
    }

    /**
     * A continuing student's parent filled the bill form on the website: the
     * school fees (first term only or the whole year, FeePlans) and the
     * school bus, shop items and pocket money. Like a Form One bill, the
     * parent gets one SMS with what is on the bill and the total, and the
     * people told of new Form One bills get one too. "Ready" the first time,
     * "changed" after that; nothing when only something was removed or
     * nothing changed, and the same bill is never texted twice.
     *
     * @param  array<string, string>  $changes  per part: created, updated, removed or unchanged (fee_plan: set, changed or unchanged)
     * @param  array{term1?: int, term2?: int}  $notice  the school's fee notice, used while the year has no class bills
     */
    public function extrasChosen(School $school, Student $student, int $year, array $changes, ?string $phone = null, ?string $link = null, array $notice = []): int
    {
        $s = self::settings($school);
        $made = array_filter($changes, fn ($change, $part) => in_array($change, $part === 'fee_plan' ? ['set', 'changed'] : ['created', 'updated'], true), ARRAY_FILTER_USE_BOTH);
        if ((! $s['extras_staff'] && ! $s['extras_parent']) || ! $made) return 0;
        if ($link) Cache::put(self::EXTRAS_LINK_CACHE.$school->id, $link, now()->addDays(60));

        return $this->asSchool($school, function () use ($s, $school, $student, $year, $phone, $link, $notice) {
            $amounts = self::billAmounts($student, $year, $notice);
            if (! $amounts) return 0;

            $student->loadMissing(['schoolClass', 'guardian' => fn ($q) => $q->withoutGlobalScopes()]);
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $hash = md5(json_encode($amounts));
            $sent = 0;

            // The parent: on the number they opened the account with on the website, else the guardian's.
            $to = $this->sms->normalizePhone($phone) ? $phone : $student->guardian?->phone;
            $key = "extras_parent:{$student->id}:{$year}:";
            if ($s['extras_parent'] && $to && ! $this->alreadySent($key.$hash)) {
                $sent += $this->sms->sendSingle($to, self::extrasParentText($t, $this->sentBefore($key) ? 'extras_parent_changed' : 'extras_parent', $amounts, [
                    'student' => self::shortName($student),
                    'first' => trim((string) $student->first_name),
                    'school' => self::signature($school, $s),
                    'year' => $year,
                ], $link), 'extras_parent', $student->guardian ? self::shortName($student->guardian) : null, $key.$hash)['sent'];
            }

            // The people chosen under "New bill from the school website (Form Two and up) → staff".
            $recipients = $s['extras_staff'] ? self::extrasStaff($school) : collect();
            $key = "extras_staff:{$student->id}:{$year}:";
            if ($recipients->isNotEmpty() && ! $this->alreadySent($key.$hash)) {
                $sent += $this->sms->sendBulk($recipients->all(), self::extrasText($t, $this->sentBefore($key) ? 'extras_staff_changed' : 'extras_staff', $amounts, [
                    'student' => self::shortName($student),
                    'first' => trim((string) $student->first_name),
                    'adm' => $student->admission_no,
                    'class' => $student->schoolClass?->name ?? '',
                    'year' => $year,
                ]), 'extras_staff', $key.$hash)['sent'];
            }

            return $sent;
        });
    }

    /**
     * The student's bill for the year, as the parent chose it: the school
     * fees (the first term only, or the whole year; the fee notice while the
     * school has made no class bill of the year), then the bus, the shop and
     * pocket money put on the account.
     *
     * @return array<string, float>  fees_term1 or fees_annual, bus, shop, pocket
     */
    private static function billAmounts(Student $student, int $year, array $notice): array
    {
        $amounts = [];
        $plan = FeePlans::of($student, $year);
        $fees = FeePlans::fees($student, $year)
            ?? ($notice ? ['term1' => (float) ($notice['term1'] ?? 0), 'term2' => (float) ($notice['term2'] ?? 0)] : null);
        if ($fees) {
            $amount = $plan === FeePlans::TERM1 ? $fees['term1'] : $fees['term1'] + $fees['term2'];
            if ($amount > 0) $amounts[$plan === FeePlans::TERM1 ? 'fees_term1' : 'fees_annual'] = $amount;
        }
        foreach ([...FeeExtras::CATEGORIES, FeeExtras::POCKET] as $category) {
            $amount = StudentBill::withoutGlobalScope('school')
                ->where('student_id', $student->id)->where('category', $category)->get()
                ->filter(fn (StudentBill $b) => (int) ($b->details['year'] ?? 0) === $year)
                ->sum(fn (StudentBill $b) => (float) $b->total_amount);
            if ($amount > 0) $amounts[$category] = $amount;
        }
        // The balance brought forward from the year before: a credit is deducted, a debt added.
        if ($amounts) {
            $carried = round((float) StudentBill::withoutGlobalScope('school')
                ->where('student_id', $student->id)->whereNotNull('carried_from_year')->where('carried_from_year', '<', $year)
                ->sum('total_amount'), 2);
            if ($carried < 0) $amounts['credit'] = $carried;
            if ($carried > 0) $amounts['debt'] = $carried;
        }

        return $amounts;
    }

    /** The bill's parts for the SMS ("basi TZS 136,000, ziada ya 2026 -TZS 200,000") and its total (never below 0). */
    private static function extrasItems(array $t, array $amounts, int $year): array
    {
        return [
            'items' => collect($amounts)
                ->map(fn ($amount, $part) => self::render($t['extras_'.$part], ['amount' => self::money(abs($amount)), 'from' => $year - 1]))
                ->implode(', '),
            'total' => self::money(max(0, array_sum($amounts))),
        ];
    }

    /** Whether an SMS of this kind was sent for the student's bill of the year before. */
    private function sentBefore(string $keyPrefix): bool
    {
        return SmsLog::where('dedupe_key', 'like', $keyPrefix.'%')->where('status', 'sent')->exists();
    }

    /** The website's fees page, as it last sent it, for the settings page's preview. */
    private const EXTRAS_LINK_CACHE = 'extras_view_url:';

    /** The parent's text, like the Form One parent's: the items, the total and the website's link, in one SMS. */
    private static function extrasParentText(array $t, string $template, array $amounts, array $vars, ?string $link): string
    {
        $vars += self::extrasItems($t, $amounts, (int) $vars['year']);
        $withoutThanks = fn (string $text) => str_replace([' Asante.', ' Thank you.'], '', $text);

        // A credit from the year before (or a debt) is named even when the list does not fit.
        $note = null;
        foreach (['credit', 'debt'] as $part) {
            if (isset($amounts[$part])) {
                $note = self::render($t['extras_note_'.$part], ['amount' => self::money(abs($amounts[$part])), 'from' => (int) $vars['year'] - 1]);
            }
        }

        // The items are kept longest: the link loses https://, then the
        // surname goes, then "Thank you", and only then the list of items;
        // then the credit or debt line, and last the total alone.
        $variants = [];
        $noteText = $note ? str_replace('{note}', $note, $t[$template.'_note']) : null;
        foreach ([
            $t[$template.'_short'] === $t[$template] ? null : $t[$template],
            $noteText,
            $t[$template.'_short'],
        ] as $text) {
            if ($text === null) continue;
            foreach ([$text, $withoutThanks($text)] as $wording) {
                foreach ([$vars['student'], $vars['first']] as $name) {
                    foreach ($link ? [$link, preg_replace('#^https?://#', '', $link)] : [null] as $url) {
                        $view = $url ? self::render($t['form_one_view_short'], ['link' => $url]) : '';
                        $variants[] = self::render($wording, ['view' => $view, 'student' => $name] + $vars);
                    }
                }
            }
            // The credit or debt matters more than the link (the parent was just on the website).
            if ($text === $noteText && $link) {
                foreach ([$vars['student'], $vars['first']] as $name) {
                    $variants[] = self::render($withoutThanks($text), ['view' => '', 'student' => $name] + $vars);
                }
            }
        }

        return self::fit($variants);
    }

    /** The staff's text, shortened until it fits in one SMS. */
    private static function extrasText(array $t, string $template, array $amounts, array $vars): string
    {
        $vars += self::extrasItems($t, $amounts, (int) $vars['year']);

        return self::fit([
            self::render($t[$template], $vars),
            self::render($t[$template.'_short'], $vars),
            self::render($t[$template.'_tiny'], $vars),
            self::render($t[$template.'_tiny'], ['student' => $vars['first']] + $vars),
        ]);
    }

    /** The school changed a Form One bill (first term only or the whole year): the new total and balance. */
    public function formOneChanged(School $school, Student $student, ?string $link = null): int
    {
        $s = self::settings($school);
        if (! $s['form_one_changed']) return 0;
        self::rememberFormOneLink($school, $link);

        return $this->asSchool($school, function () use ($s, $school, $student, $link) {
            $student->loadMissing(['guardian' => fn ($q) => $q->withoutGlobalScopes()]);
            if (! $student->guardian?->phone) return 0;
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $totals = FeeAccount::summary($student)['totals'];

            return $this->sms->sendSingle($student->guardian->phone, self::fit(self::formOneVariants($t, 'form_one_changed', [
                'total' => self::money($totals['billed']),
                'balance' => self::money($totals['balance']),
                'school' => self::signature($school, $s),
            ], $student, $link)), 'form_one_changed', self::shortName($student->guardian))['sent'];
        });
    }

    /**
     * Staff wrote a message to the parent on the website's Form One bill:
     * the message itself when it fits in one SMS, else a short note to read
     * it on the bill page (a long message is never cut).
     */
    public function formOneMessage(School $school, Student $student, string $message, ?string $link = null): int
    {
        $s = self::settings($school);
        if (! $s['form_one_message']) return 0;
        self::rememberFormOneLink($school, $link);

        return $this->asSchool($school, function () use ($s, $school, $student, $message, $link) {
            $student->loadMissing(['guardian' => fn ($q) => $q->withoutGlobalScopes()]);
            if (! $student->guardian?->phone) return 0;
            $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
            $vars = ['message' => self::clean(preg_replace('/\s+/', ' ', $message)), 'school' => self::signature($school, $s)];

            $fits = array_values(array_filter(
                self::formOneVariants($t, 'form_one_message', $vars, $student, $link, ['form_one_message_view']),
                fn ($text) => mb_strlen($text) <= self::SMS_LENGTH,
            ));
            $text = $fits[0] ?? self::fit(self::formOneVariants($t, 'form_one_message_notice', $vars, $student, $link, ['']));

            return $this->sms->sendSingle($student->guardian->phone, $text, 'form_one_message', self::shortName($student->guardian))['sent'];
        });
    }

    /**
     * The people told of each new Form One bill: staff in the roles chosen
     * (phone from their account or staff record) and the other numbers
     * listed, each once.
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    public static function formOneStaff(School $school): Collection
    {
        $s = self::settings($school);

        return self::staffAndPeople($school, (array) $s['form_one_roles'], (array) $s['form_one_numbers']);
    }

    /**
     * The people told of each continuing student's bill made on the website
     * (Form Two and up): their own roles and numbers, or, until those are
     * saved once, the same people as for Form One.
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    public static function extrasStaff(School $school): Collection
    {
        $s = self::settings($school);

        return self::staffAndPeople($school, (array) ($s['extras_roles'] ?? $s['form_one_roles']), (array) ($s['extras_numbers'] ?? $s['form_one_numbers']));
    }

    /** Staff in these roles (phone from their account or staff record) and the people listed, each once. */
    private static function staffAndPeople(School $school, array $roles, array $numbers): Collection
    {
        $sms = app(SmsService::class);
        $others = self::people($numbers);

        $bound = app()->bound('currentSchool');
        if (! $bound) app()->instance('currentSchool', $school);
        try {
            $staff = self::admissionStaff($roles);
        } finally {
            if (! $bound) app()->forgetInstance('currentSchool');
        }

        return $staff->concat($others)
            ->filter(fn ($r) => $sms->normalizePhone($r['phone']))
            ->unique(fn ($r) => $sms->normalizePhone($r['phone']))
            ->values();
    }

    /**
     * People listed by phone and name under SMS → Automatic SMS (no account needed).
     *
     * @return Collection<int, array{phone:string, name:string}>
     */
    private static function people(array $list): Collection
    {
        return collect($list)->map(fn ($p) => ['phone' => (string) ($p['phone'] ?? ''), 'name' => trim((string) ($p['name'] ?? ''))]);
    }

    /**
     * Texts from the longest to the shortest: the full name, then the first
     * name; the link with https://, then without; the short wording last.
     * $views names the template that carries the link (none for a notice,
     * where {link} is in the text itself).
     */
    private static function formOneVariants(array $t, string $key, array $vars, Student $student, ?string $link, ?array $views = null): array
    {
        $views ??= ['form_one_view', 'form_one_view_short'];
        $links = $link ? [$link, preg_replace('#^https?://#', '', $link)] : [''];
        $templates = isset($t[$key.'_short']) ? [$key, $key.'_short'] : [$key];
        $variants = [];

        foreach ([self::shortName($student), trim((string) $student->first_name)] as $name) {
            foreach ($templates as $i => $template) {
                $view = $views[min($i, count($views) - 1)];
                foreach ($links as $url) {
                    $variants[] = self::render($t[$template], $vars + [
                        'student' => $name,
                        'link' => $url,
                        'view' => $view !== '' && $url !== '' ? self::render($t[$view], ['link' => $url]) : '',
                    ]);
                }
            }
        }

        return array_values(array_unique($variants));
    }

    /** The website's "Find my bill" link, kept for the previews on SMS → Automatic SMS. */
    private static function rememberFormOneLink(School $school, ?string $link): void
    {
        if ($link) Cache::forever("form_one_find_url:{$school->id}", $link);
    }

    private static function formOnePreview(School $school, array $settings, string $key): string
    {
        $t = self::TEMPLATES[$settings['language']] ?? self::TEMPLATES['sw'];
        $student = new Student(['first_name' => 'Neema', 'last_name' => 'Mushi']);
        // The link the website last sent, else one on the school's website.
        $site = rtrim(preg_replace('#^(?!https?://)#', 'https://', trim((string) $school->website) ?: 'school.ac.tz'), '/');
        $link = Cache::get("form_one_find_url:{$school->id}", $site.'/form-one/find');
        $vars = [
            'total' => '1,705,000',
            'balance' => '1,205,000',
            'message' => $settings['language'] === 'en'
                ? 'Dear parent, please bring the birth certificate on the reporting day.'
                : 'Mpendwa mzazi, tafadhali leta cheti cha kuzaliwa siku ya kuripoti.',
            'school' => self::signature($school, $settings),
        ];

        return self::fit(self::formOneVariants($t, $key, $vars, $student, $link, $key === 'form_one_message' ? ['form_one_message_view'] : null));
    }

    /**
     * Each student's whole fee balance (every bill, credits and debts from
     * earlier years included), for students who owe and have a guardian
     * phone. Used by SMS → Fee Balances to count and to send.
     *
     * @return Collection<int, array{student:Student, phone:string, balance:float, message:string}>
     */
    public static function balanceMessages(School $school, Collection $students, ?string $payInfo = null): Collection
    {
        $s = self::settings($school);
        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $balances = StudentBill::withoutGlobalScope('school')
            ->whereIn('student_id', $students->pluck('id'))
            ->groupBy('student_id')
            ->selectRaw('student_id, SUM(balance) as balance')
            ->pluck('balance', 'student_id');
        $sms = app(SmsService::class);
        $pay = self::clean($payInfo ?? $s['pay_info']);

        return $students
            ->map(function (Student $student) use ($balances, $sms, $t, $pay, $school, $s) {
                $balance = (float) ($balances[$student->id] ?? 0);
                $phone = $student->guardian?->phone;
                if ($balance <= 0 || ! $sms->normalizePhone($phone)) return null;

                $vars = [
                    'student' => self::shortName($student),
                    'class'   => $student->class?->name ?? $student->schoolClass?->name,
                    'balance' => self::money($balance),
                    'pay'     => $pay,
                    'school'  => self::signature($school, $s),
                ];

                return [
                    'student' => $student,
                    'phone'   => $phone,
                    'balance' => $balance,
                    'message' => self::fit([
                        self::render($t['balance'], $vars),
                        self::render($t['balance_short'], $vars),
                        self::render($t['balance_short'], ['student' => trim($student->first_name)] + $vars),
                    ]),
                ];
            })
            ->filter()->values();
    }

    /**
     * Text each parent their child's fee balance, once a day at most: when a
     * run is cut short, sending again reaches only the parents not yet texted.
     *
     * @return array{sent:int, skipped:int}
     */
    public function balances(School $school, Collection $students, ?string $payInfo = null): array
    {
        if (function_exists('set_time_limit')) @set_time_limit(0);
        ignore_user_abort(true);

        return $this->asSchool($school, function () use ($school, $students, $payInfo) {
            $sent = $skipped = 0;
            foreach (self::balanceMessages($school, $students, $payInfo) as $row) {
                $key = 'balance:' . $row['student']->id . ':' . now()->toDateString();
                if ($this->alreadySent($key)) {
                    $skipped++;
                    continue;
                }
                $guardian = $row['student']->guardian;
                $sent += $this->sms->sendSingle($row['phone'], $row['message'], 'balance', $guardian ? self::shortName($guardian) : null, $key)['sent'];
            }

            return ['sent' => $sent, 'skipped' => $skipped];
        });
    }

    /**
     * Daily run (sms:fee-reminders): bills with a balance that fall due in
     * `reminder_days` days get a reminder; bills due today get a last-day notice.
     *
     * @return array{sent:int, checked:int}
     */
    public function feeReminders(School $school, ?Carbon $today = null): array
    {
        $s = self::settings($school);
        if (! $s['fee_reminder']) return ['sent' => 0, 'checked' => 0];

        $today = ($today ?? now())->copy()->startOfDay();
        $ahead = $today->copy()->addDays(max(1, (int) $s['reminder_days']));
        $t = self::TEMPLATES[$s['language']] ?? self::TEMPLATES['sw'];
        $sent = 0;

        // Form One registrations are left out: the school pays per SMS, and
        // their parents follow the bill on the website until admission.
        $bills = StudentBill::with('bill', 'student.guardian')
            ->whereHas('student', fn ($q) => $q->where('students.status', '!=', Student::STATUS_REGISTERED))
            ->where('balance', '>', 0)
            ->whereIn('status', ['unpaid', 'partial'])
            ->where(function ($q) use ($today, $ahead) {
                $q->whereDate('due_date', $today)->orWhereDate('due_date', $ahead);
            })
            ->get();

        foreach ($bills as $sb) {
            $guardian = $sb->student?->guardian;
            if (! $guardian?->phone) continue;

            $dueToday = $sb->due_date->isSameDay($today);
            $key = 'fee:' . $sb->id . ':' . $sb->due_date->toDateString() . ':' . ($dueToday ? 'due' : 'ahead');
            if ($this->alreadySent($key)) continue;

            $vars = [
                'bill'    => $sb->bill?->title ?? 'ada',
                'student' => trim("{$sb->student->first_name} {$sb->student->last_name}"),
                'balance' => self::money($sb->balance),
                'due'     => $sb->due_date->format('d/m/Y'),
                'school'  => self::signature($school, $s),
            ];
            $kind = $dueToday ? 'fee_due' : 'fee_reminder';
            $msg = self::fit([self::render($t[$kind], $vars), self::render($t[$kind.'_short'], $vars)]);
            $sent += $this->sms->sendSingle($guardian->phone, $msg, 'fee_reminder', trim("{$guardian->first_name} {$guardian->last_name}"), $key)['sent'];
        }

        return ['sent' => $sent, 'checked' => $bills->count()];
    }

    /**
     * Run a notification after the response has been sent, so a slow SMS
     * gateway never delays saving a register or recording a payment.
     */
    public static function afterResponse(callable $send): void
    {
        // Once: an app that serves several requests (queue workers, tests)
        // runs every terminating callback again at each request's end.
        $done = false;
        app()->terminating(function () use ($send, &$done) {
            if ($done) return;
            $done = true;
            try {
                $send(app(self::class));
            } catch (\Throwable $e) {
                Log::error('Automatic parent SMS failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        });
    }
}
