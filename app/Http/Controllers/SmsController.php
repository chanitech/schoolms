<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\SchoolClass;
use App\Models\SmsLog;
use App\Models\Staff;
use App\Models\Student;
use App\Services\ParentSms;
use App\Services\ClearedToReportSms;
use App\Services\FirstTermClearance;
use App\Services\WeeklyFeesSummary;
use App\Services\SmsService;
use Illuminate\Http\Request;

class SmsController extends Controller
{
    public function __construct(private SmsService $sms)
    {
        $this->middleware('permission:send sms');
    }

    public function compose()
    {
        $classes = SchoolClass::orderBy('name')->get(['id', 'name']);

        return view('sms.compose', compact('classes'));
    }

    public function send(Request $request)
    {
        $data = $request->validate([
            'audience'  => 'required|in:all_guardians,class_guardians,all_staff,custom',
            'class_id'  => 'required_if:audience,class_guardians|nullable|exists:school_classes,id',
            'custom_numbers' => 'required_if:audience,custom|nullable|string',
            'message'   => 'required|string|max:918', // 6 SMS segments (153 chars x 6)
        ]);

        $recipients = match ($data['audience']) {
            'all_guardians' => Guardian::whereNotNull('phone')->get(['first_name', 'last_name', 'phone'])
                ->map(fn($g) => ['name' => trim("{$g->first_name} {$g->last_name}"), 'phone' => $g->phone]),

            'class_guardians' => Guardian::whereHas('students', fn($q) => $q->where('class_id', $data['class_id']))
                ->whereNotNull('phone')->get(['first_name', 'last_name', 'phone'])
                ->map(fn($g) => ['name' => trim("{$g->first_name} {$g->last_name}"), 'phone' => $g->phone]),

            'all_staff' => Staff::whereNotNull('phone')->get(['first_name', 'last_name', 'phone'])
                ->map(fn($s) => ['name' => trim("{$s->first_name} {$s->last_name}"), 'phone' => $s->phone]),

            'custom' => collect(preg_split('/[\s,;\n]+/', $data['custom_numbers'], -1, PREG_SPLIT_NO_EMPTY))
                ->map(fn($p) => ['name' => null, 'phone' => $p]),
        };

        if ($recipients->isEmpty()) {
            return back()->withInput()->with('error', 'No recipients found for that audience.');
        }

        $result = $this->sms->sendBulk($recipients->all(), $data['message'], 'announcement');

        if ($result['error'] && $result['sent'] === 0) {
            return back()->withInput()->with('error', 'Sending failed: ' . $result['error']);
        }

        $summary = "{$result['sent']} sent";
        if ($result['invalid']) $summary .= ", {$result['invalid']} skipped (invalid number)";
        if ($result['failed']) $summary .= ", {$result['failed']} failed";

        return redirect()->route('sms.index')->with('success', "Message sent — {$summary}.");
    }

    /** Per-school switches for automatic parent SMS. */
    public function automatic()
    {
        abort_unless(app()->bound('currentSchool'), 404, 'Open a school first.');
        $school = app('currentSchool');
        $settings = ParentSms::settings($school);
        $previews = ParentSms::previews($school, $settings);
        $configured = $this->sms->isConfigured();
        $counts = SmsLog::whereIn('category', ['absence', 'results', 'receipt', 'fee_reminder', 'not_accepted', 'accountant_alert', 'admitted', 'admitted_staff', 'weekly_summary', 'cleared_staff', 'cleared_parent', 'form_one_registered', 'form_one_staff', 'form_one_changed', 'form_one_message', 'extras_staff', 'extras_parent'])
            ->where('created_at', '>=', now()->subDays(30))->where('status', 'sent')
            ->selectRaw('category, count(*) as n')->groupBy('category')->pluck('n', 'category');

        // Roles that can be told when a Form One student is admitted (second master, registrar...).
        $roles = $this->staffRoles();
        $admissionStaff = ParentSms::admissionStaff((array) $settings['admitted_roles']);
        $formOneStaff = ParentSms::formOneStaff($school);
        $extrasStaff = ParentSms::extrasStaff($school);
        $bankStaff = ParentSms::bankStaff($school);
        $parentNumbers = ParentSms::parentNumbers($school);
        // The people listed under "Also tell" of the website payment alert, as they are texted.
        $paymentPeople = collect((array) $settings['payment_numbers'])
            ->map(fn ($p) => ['phone' => ParentSms::firstPhone($p['phone'] ?? ''), 'name' => trim((string) ($p['name'] ?? ''))])
            ->filter(fn ($p) => $p['phone'])->values();
        // Staff in the roles ticked who are not texted for want of a valid mobile number.
        $noPhone = [
            'admitted' => ParentSms::staffWithoutPhone($school, (array) $settings['admitted_roles']),
            'form_one' => ParentSms::staffWithoutPhone($school, (array) $settings['form_one_roles']),
            'extras'   => ParentSms::staffWithoutPhone($school, (array) ($settings['extras_roles'] ?? $settings['form_one_roles'])),
            'cleared'  => ParentSms::staffWithoutPhone($school, (array) $settings['cleared_roles']),
            'summary'  => ParentSms::staffWithoutPhone($school, (array) $settings['summary_roles']),
        ];

        // The weekly summary with this school's real figures, and who gets it.
        $previews['weekly_summary'] = WeeklyFeesSummary::message(WeeklyFeesSummary::figures($school), $settings['language'], null);
        $summaryStaff = WeeklyFeesSummary::recipients($school, (array) $settings['summary_roles']);

        // The weekly "cleared to report" count, with sample numbers, and who gets it.
        $previews['cleared_staff'] = ClearedToReportSms::message(['new' => 87, 'year' => FirstTermClearance::year($school) ?? now()->year,
            'since' => ClearedToReportSms::sendAt($school)->subWeek(), 'cleared' => 341, 'total' => 610], $settings['language']);
        $clearedStaff = ParentSms::admissionStaff((array) $settings['cleared_roles']);
        $clearedWaiting = ParentSms::clearedWaiting($school);
        $clearedReport = ParentSms::clearedReport($school);

        return view('sms.automatic', compact('school', 'settings', 'previews', 'configured', 'counts', 'roles', 'admissionStaff', 'formOneStaff', 'extrasStaff', 'noPhone', 'bankStaff', 'parentNumbers', 'paymentPeople', 'summaryStaff', 'clearedStaff', 'clearedWaiting', 'clearedReport'));
    }

    public function saveAutomatic(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['Admin', 'Principal']) || $request->user()->is_super_admin, 403,
            'Only the head of school or an admin can change automatic SMS, since each message is paid for.');

        $data = $request->validate([
            'language'      => 'required|in:sw,en',
            'reminder_days' => 'required|integer|in:1,2,3,5,7,14',
            'signature'     => 'nullable|string|max:30',
            // Beem sender names: up to 11 letters or digits.
            'sender_id'     => ['nullable', 'string', 'max:11', 'regex:/^[A-Za-z0-9 ]+$/'],
            'admitted_roles'   => 'nullable|array',
            'admitted_roles.*' => ['string', \Illuminate\Validation\Rule::in($this->staffRoles()->all())],
            'summary_roles'    => 'nullable|array',
            'summary_roles.*'  => ['string', \Illuminate\Validation\Rule::in($this->staffRoles()->all())],
            'summary_day'      => 'nullable|integer|between:1,7',
            'summary_hour'     => 'nullable|integer|between:5,20',
            'cleared_roles'    => 'nullable|array',
            'cleared_roles.*'  => ['string', \Illuminate\Validation\Rule::in($this->staffRoles()->all())],
            'cleared_day'      => 'nullable|integer|between:1,7',
            'cleared_hour'     => 'nullable|integer|between:5,20',
            'form_one_roles'   => 'nullable|array',
            'form_one_roles.*' => ['string', \Illuminate\Validation\Rule::in($this->staffRoles()->all())],
            // One person per line: phone, then name (no ShulePRO account needed).
            'form_one_numbers' => 'nullable|string|max:2000',
            'extras_roles'     => 'nullable|array',
            'extras_roles.*'   => ['string', \Illuminate\Validation\Rule::in($this->staffRoles()->all())],
            'extras_numbers'   => 'nullable|string|max:2000',
            'payment_numbers' => 'nullable|string|max:2000',
        ], [
            'sender_id.regex' => 'The sender name can only have letters, digits and spaces (up to 11).',
        ]);

        $numbers = $this->formOneNumbers((string) ($data['form_one_numbers'] ?? ''));
        if (is_string($numbers)) {
            return back()->withInput()->withErrors(['form_one_numbers' => $numbers]);
        }
        $extrasNumbers = $this->formOneNumbers((string) ($data['extras_numbers'] ?? ''));
        if (is_string($extrasNumbers)) {
            return back()->withInput()->withErrors(['extras_numbers' => $extrasNumbers]);
        }
        $paymentNumbers = $this->formOneNumbers((string) ($data['payment_numbers'] ?? ''));
        if (is_string($paymentNumbers)) {
            return back()->withInput()->withErrors(['payment_numbers' => $paymentNumbers]);
        }

        abort_unless(app()->bound('currentSchool'), 404, 'Open a school first.');
        $school = app('currentSchool');
        $old = ParentSms::settings($school);
        $school->sms_settings = [
            'absence'       => $request->boolean('absence'),
            'results'       => $request->boolean('results'),
            'receipt'       => $request->boolean('receipt'),
            'fee_reminder'  => $request->boolean('fee_reminder'),
            'not_accepted'  => $request->boolean('not_accepted'),
            'accountant_alert' => $request->boolean('accountant_alert'),
            'payment_numbers' => $paymentNumbers,
            'form_one_registered' => $request->boolean('form_one_registered'),
            'form_one_staff' => $request->boolean('form_one_staff'),
            'form_one_roles' => array_values($data['form_one_roles'] ?? []),
            'form_one_numbers' => $numbers,
            'form_one_changed' => $request->boolean('form_one_changed'),
            'form_one_message' => $request->boolean('form_one_message'),
            'extras_staff' => $request->boolean('extras_staff'),
            'extras_roles' => array_values($data['extras_roles'] ?? []),
            'extras_numbers' => $extrasNumbers,
            'extras_parent' => $request->boolean('extras_parent'),
            'admitted'      => $request->boolean('admitted'),
            'admitted_staff' => $request->boolean('admitted_staff'),
            'admitted_roles' => array_values($data['admitted_roles'] ?? []),
            'weekly_summary' => $request->boolean('weekly_summary'),
            'summary_roles' => array_values($data['summary_roles'] ?? []),
            'summary_day'   => (int) ($data['summary_day'] ?? $old['summary_day']),
            'summary_hour'  => (int) ($data['summary_hour'] ?? $old['summary_hour']),
            'cleared_parent' => $request->boolean('cleared_parent'),
            'cleared_staff' => $request->boolean('cleared_staff'),
            'cleared_roles' => array_values($data['cleared_roles'] ?? []),
            'cleared_day'   => (int) ($data['cleared_day'] ?? $old['cleared_day']),
            'cleared_hour'  => (int) ($data['cleared_hour'] ?? $old['cleared_hour']),
            'language'      => $data['language'],
            'reminder_days' => (int) $data['reminder_days'],
            'signature'     => ($data['signature'] ?? null) ?: null,
            'sender_id'     => trim((string) ($data['sender_id'] ?? '')) ?: null,
            'pay_info'      => $old['pay_info'],
        ];
        $school->save();


        return redirect()->route('sms.automatic')->with('success', 'Automatic SMS settings saved.');
    }

    /** "Send now": this week's fees summary to the staff in the roles saved (once per person per week). */
    public function sendSummary(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['Admin', 'Principal']) || $request->user()->is_super_admin, 403,
            'Only the head of school or an admin can send the summary, since each message is paid for.');
        abort_unless(app()->bound('currentSchool'), 404, 'Open a school first.');
        $school = app('currentSchool');

        if (! $this->sms->isConfigured()) {
            return redirect()->route('sms.automatic')->with('error', 'SMS is not set up on this server yet.');
        }

        $result = WeeklyFeesSummary::send($school);

        return redirect()->route('sms.automatic')->with($result['sent'] > 0 ? 'success' : 'error', match (true) {
            $result['people'] === 0 => 'Nobody in the roles saved has a phone on their staff record. Tick the roles, save, and add the phones first.',
            $result['sent'] === 0   => 'This week\'s summary has already been sent to everyone in the roles saved.',
            default                 => "Weekly summary sent to {$result['sent']} of {$result['people']} staff.",
        });
    }

    /**
     * "0713 000 000 Head of school" per line → [['phone' => ..., 'name' => ...]],
     * or what is wrong with a line.
     *
     * @return list<array{phone:string, name:string}>|string
     */
    private function formOneNumbers(string $text): array|string
    {
        $people = [];
        foreach (preg_split('/\R/', $text) as $i => $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (! preg_match('/^(\+?[\d\s().-]{9,20})[\s,;:\-]*(\p{L}.*)?$/u', $line, $m) || ! $this->sms->normalizePhone($m[1])) {
                return 'Line '.($i + 1).' ("'.\Illuminate\Support\Str::limit($line, 40).'") does not start with a valid Tanzanian phone number. Write the phone, then the name, for example: 0713 000 000 Head of school';
            }
            $people[] = ['phone' => trim($m[1]), 'name' => trim($m[2] ?? '')];
        }
        if (count($people) > 10) {
            return 'Up to 10 people can be listed here: each one costs an SMS every time.';
        }

        return $people;
    }

    /** Staff roles (every role but the parents'). */
    private function staffRoles()
    {
        return \Spatie\Permission\Models\Role::where('name', '!=', 'guardian')->orderBy('name')->pluck('name')->unique()->values();
    }

    /** Students whose fee balance SMS can be sent: one class, or every class. */
    private function balanceStudents(?string $classId)
    {
        return Student::with(['guardian', 'class'])
            ->where('status', 'active')
            ->when($classId && $classId !== 'all', fn ($q) => $q->where('class_id', $classId))
            ->orderBy('admission_no')
            ->get();
    }

    /** SMS → Fee Balances: text each parent their child's whole fee balance. */
    public function balances(Request $request)
    {
        abort_unless(app()->bound('currentSchool'), 404, 'Open a school first.');
        $school = app('currentSchool');
        $settings = ParentSms::settings($school);
        $classes = SchoolClass::orderBy('name')->get(['id', 'name']);
        $classId = $request->query('class_id');
        $payInfo = $request->has('pay_info') ? (string) $request->query('pay_info') : $settings['pay_info'];

        $summary = null;
        if ($classId) {
            $students = $this->balanceStudents($classId);
            $rows = ParentSms::balanceMessages($school, $students, $payInfo);
            $owing = $students->count() - $rows->count();
            $sentToday = SmsLog::where('category', 'balance')->where('status', 'sent')
                ->whereIn('dedupe_key', $rows->map(fn ($r) => 'balance:' . $r['student']->id . ':' . now()->toDateString()))
                ->count();
            $summary = [
                'students'   => $students->count(),
                'recipients' => $rows->count(),
                'others'     => $owing,
                'sent_today' => $sentToday,
                'total'      => $rows->sum('balance'),
                'samples'    => $rows->take(3)->pluck('message'),
                'longest'    => $rows->max(fn ($r) => mb_strlen($r['message'])) ?? 0,
            ];
        }
        $configured = $this->sms->isConfigured();

        return view('sms.balances', compact('school', 'settings', 'classes', 'classId', 'payInfo', 'summary', 'configured'));
    }

    public function sendBalances(Request $request)
    {
        abort_unless(app()->bound('currentSchool'), 404, 'Open a school first.');
        $data = $request->validate([
            'class_id' => 'required|string',
            'pay_info' => 'nullable|string|max:60',
        ]);
        abort_unless($data['class_id'] === 'all' || SchoolClass::whereKey($data['class_id'])->exists(), 404);

        $school = app('currentSchool');
        $payInfo = trim((string) ($data['pay_info'] ?? '')) ?: null;
        // Remember the payment line for next time.
        $school->sms_settings = array_merge(ParentSms::settings($school), ['pay_info' => $payInfo]);
        $school->save();

        $students = $this->balanceStudents($data['class_id']);
        $count = ParentSms::balanceMessages($school, $students, $payInfo)->count();
        if ($count === 0) {
            return back()->with('error', 'No parent to text: nobody in this class owes, or their guardians have no valid phone number.');
        }

        ParentSms::afterResponse(fn (ParentSms $sms) => $sms->balances($school, $students, $payInfo));

        return redirect()->route('sms.balances', ['class_id' => $data['class_id']])->with('success',
            "Sending the fee balance to {$count} parent(s). They appear under Sent Messages within a few minutes. "
            . 'If some did not go out, press Send again: parents already texted today are skipped.');
    }

    public function index(Request $request)
    {
        $query = SmsLog::with('sender')->latest();
        if ($request->filled('status')) $query->where('status', $request->status);
        if ($request->filled('category')) $query->where('category', $request->category);

        $logs = $query->paginate(30)->withQueryString();

        // For each failed row: when the same text later reached the same number.
        $failed = $logs->getCollection()->where('status', 'failed');
        $later = $failed->isEmpty() ? collect() : SmsLog::where('status', 'sent')
            ->whereIn('recipient_phone', $failed->pluck('recipient_phone')->unique()->all())
            ->where('created_at', '>=', $failed->min('created_at'))
            ->get(['recipient_phone', 'message', 'created_at']);
        $resentAt = $failed->mapWithKeys(fn ($log) => [$log->id => $later
            ->first(fn ($s) => $s->recipient_phone === $log->recipient_phone && $s->message === $log->message && $s->created_at->gte($log->created_at))?->created_at]);

        return view('sms.index', compact('logs', 'resentAt'));
    }
}
