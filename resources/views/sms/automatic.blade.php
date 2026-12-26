@extends('adminlte::page')

@section('title', 'Automatic SMS')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h1 class="m-0"><i class="fas fa-robot mr-2"></i>Automatic SMS to Parents</h1>
        <a href="{{ route('sms.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-history mr-1"></i> Sent Messages
        </a>
    </div>
@stop

@section('content')
<div class="container-fluid">
    @include('partials.flash')
    @include('sms.partials.credit')
    @if($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    @unless($configured)
    <div class="alert alert-warning">
        <i class="fas fa-exclamation-circle mr-1"></i>
        The SMS gateway is not connected yet. You can choose your settings now; messages start going out once
        <code>BEEM_API_KEY</code> and <code>BEEM_SECRET_KEY</code> are set.
    </div>
    @endunless

    @php
        $canEdit = auth()->user()->hasAnyRole(['Admin', 'Principal']) || auth()->user()->is_super_admin;
        // "Asha Mussa (0713 000 000)": the number each person is texted on.
        $told = fn ($people) => collect($people)->map(function ($p) {
            $local = \App\Support\PhoneNumber::local($p['phone'] ?? '') ?? ($p['phone'] ?? '');
            $local = preg_replace('/^(0\d{3})(\d{3})(\d{3})$/', '$1 $2 $3', $local);

            return trim(($p['name'] ?? '') !== '' ? "{$p['name']} ({$local})" : $local);
        })->implode(', ');
        // Parent SMS: who gets them, and which list of parents (shown under "Parents' numbers").
        $parentWho = [
            'absence'      => ['each absent student\'s parent, on the guardian\'s phone', 'students'],
            'results'      => ['the parent of each student in the exam, on the guardian\'s phone', 'students'],
            'receipt'      => ['the parent of the student who paid, on the guardian\'s phone', 'students'],
            'fee_reminder' => ['the parent of each student with an unpaid balance, on the guardian\'s phone', 'students'],
            'not_accepted' => ['the parent who recorded the payment, on the number they typed on the website, else the guardian\'s phone', 'students'],
            'extras_parent' => ['the parent who filled in the bill, on the number they opened the account with on the website, else the guardian\'s phone', 'students'],
            'cleared_parent' => ['the parent of each student cleared to report, on the guardian\'s phone', 'students'],
            'form_one_registered' => ['the parent who sent the joining form, on the custodian\'s phone from the form', 'form_one'],
            'form_one_changed' => ['the parent of that Form One bill, on the custodian\'s phone from the joining form', 'form_one'],
            'form_one_message' => ['the parent of that Form One bill, on the custodian\'s phone from the joining form', 'form_one'],
            'admitted'     => ['the parent of the student admitted, on the custodian\'s phone from the joining form', 'form_one'],
        ];
        $parentLists = ['students' => 'Students', 'form_one' => 'Form One registrations'];
    @endphp

    <form method="POST" action="{{ route('sms.automatic.save') }}">
        @csrf
        <div class="row">
            <div class="col-lg-7">
                @php
                    $items = [
                        'absence'      => ['fas fa-user-times', 'Absent from school', 'When a student is marked <b>Absent</b> in today\'s register, their parent gets an SMS. Sent once per student per day.'],
                        'results'      => ['fas fa-poll', 'Results published', 'When the head of school publishes an exam, parents of students in that exam get one SMS.'],
                        'receipt'      => ['fas fa-receipt', 'Payment receipt', 'When a payment is recorded, the parent gets the amount, the remaining balance and the receipt number. When the payment completes the first term (Students → Cleared to report), the same SMS says the student may report.'],
                        'fee_reminder' => ['fas fa-bell', 'Fee reminders', 'Each morning at 08:00, parents with an unpaid balance get a reminder before the due date and on the due date. Only bills with a due date are reminded: set it when you make or edit a class bill.'],
                        'not_accepted' => ['fas fa-times-circle', 'Payment not accepted', 'When the accountant flags a payment a parent recorded on the school website, the parent is told, with the reason you write when flagging it.'],
                        'accountant_alert' => ['fas fa-user-tie', 'New website payment → bank\'s accountant', 'When a parent records a payment on the school website (Form One or continuing students), the accountant of that bank (Staff → Fees bank) gets an SMS to verify it. Their phone comes from their staff record. If that bank has nobody with a phone, one treasurer gets it. The other people listed below (for example the head of school) get the same SMS for every website payment.'],
                        'form_one_registered' => ['fas fa-file-invoice', 'New Form One bill → parent', 'When a parent sends the joining form on the school website, they get one SMS with the bill total and the link to "Find my bill". Bills moved from the website\'s old records and later edits send nothing. The school website sends no SMS of its own: every Form One SMS is switched on here.'],
                        'form_one_staff' => ['fas fa-user-plus', 'New Form One bill → staff', 'The staff in the roles ticked below and the other people listed (for example the head of school) get one SMS for each new bill, with how many have registered for the year so far. A staff member\'s phone comes from their account or staff record.'],
                        'extras_parent' => ['fas fa-file-invoice-dollar', 'New bill from the school website (Form Two and up) → parent', 'When the parent of a continuing student fills the bill form on the school website (school fees for the first term only or the whole year, and the school bus, shop items and pocket money), they get one SMS like the Form One parent: what is on the bill, the total, and the link to the website\'s fees page. It goes to the number they opened the account with on the website. A later change sends "imebadilishwa" with the new total; removing something sends nothing, and the same bill is not texted twice. When they pay, the bank\'s accountant is told by "New website payment".'],
                        'extras_staff' => ['fas fa-bus', 'New bill from the school website (Form Two and up) → staff', 'When the parent of a continuing student fills the bill form on the school website, the staff in the roles ticked below and the other people listed (for example the head of school) get one SMS with the fees chosen (first term or whole year), the bus, shop and pocket money, a credit or debt from last year, and the total. A later change sends "imebadilishwa"; removing something sends nothing, and the same bill is not texted twice. A staff member\'s phone comes from their account or staff record.'],
                        'form_one_changed' => ['fas fa-exchange-alt', 'Form One bill changed by the school → parent', 'When the treasurer changes a bill between the first term only and the whole year on the school website, the parent gets the new total and balance. A parent who adds the second term themselves is not texted.'],
                        'form_one_message' => ['fas fa-comment-dots', 'Message on a Form One bill → parent', 'When staff write a message to the parent on the school website\'s bill page, the parent gets it by SMS. A message longer than one SMS is not cut: the parent gets a short note to read it on the bill page. The preview uses a sample message.'],
                        'admitted'     => ['fas fa-user-check', 'Form One student admitted → parent', 'When the school admits a Form One registration (Students Management → Form One registrations → Admit), the parent gets the class and the admission number.'],
                        'admitted_staff' => ['fas fa-user-graduate', 'Form One student admitted → staff', 'The staff in the roles ticked below (for example the second master or the registrar) get one SMS per admission, with how many of the year\'s Form One are admitted so far. The person who admitted the student is not texted.'],
                        'cleared_parent' => ['fas fa-door-open', 'Student cleared to report → parent (once a year)', 'When a student\'s first-term fees and any old debt are paid (Students → Cleared to report), the parent gets one SMS at once that the student is welcome to report. Once per student per year: when the payment receipt already said so, nothing more is sent. Form One students get the admission SMS instead. Students cleared before it was switched on are texted too, right after it is switched on and while ShulePRO is in use, unless their receipt or admission SMS already told the parent.'],
                        'cleared_staff' => ['fas fa-clipboard-check', 'Students cleared to report → staff (once a week)', 'Once a week, on the day and from the hour chosen below, the staff in the roles ticked (for example the registrar) get one SMS with how many students were cleared to report since the last one (first-term fees and any old debt paid) and the total so far. Nothing is sent in a week nobody was cleared. The names are on Students → Cleared to report. It goes out the first time anyone opens ShulePRO after that time, so nothing has to be set up on the server. The preview uses sample numbers.'],
                        'weekly_summary' => ['fas fa-chart-pie', 'Weekly fees summary → treasurer and accountants', 'Once a week, on the day and from the hour chosen below, the staff in the roles ticked get one SMS with the year\'s fees for all students (Form One registrations included): billed, paid, balance, the debt left from earlier years and the website payments waiting for verification. An accountant with a fees bank (Staff → Fees bank) sees their own bank\'s waiting payments. Nothing is sent to someone whose figures are the same as in their last summary, so a week with no change costs nothing. It goes out the first time anyone opens ShulePRO after that time, so nothing has to be set up on the server. The preview uses today\'s figures.'],
                    ];
                @endphp
                <div class="card card-outline card-primary">
                    <div class="card-header"><h3 class="card-title">What to send</h3></div>
                    <div class="card-body p-0">
                        <ul class="list-group list-group-flush">
                        @foreach($items as $key => [$icon, $label, $help])
                            <li class="list-group-item">
                                <div class="d-flex align-items-start">
                                    <div class="custom-control custom-switch mt-1">
                                        <input type="checkbox" class="custom-control-input" id="sw-{{ $key }}" name="{{ $key }}" value="1"
                                               {{ $settings[$key] ? 'checked' : '' }} {{ $canEdit ? '' : 'disabled' }}>
                                        <label class="custom-control-label" for="sw-{{ $key }}"></label>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="font-weight-bold"><i class="{{ $icon }} mr-1 text-muted"></i>{{ $label }}
                                            @if(($counts[$key] ?? 0) > 0)
                                                <span class="badge badge-light border ml-1">{{ $counts[$key] }} sent in 30 days</span>
                                            @endif
                                        </div>
                                        <div class="text-muted small">{!! $help !!}</div>
                                        @if(isset($parentWho[$key]))
                                            @php
                                                [$who, $list] = $parentWho[$key];
                                                $rows = $parentNumbers[$list];
                                                $valid = $rows->whereNotNull('phone')->count();
                                            @endphp
                                            <div class="small mt-1">
                                                <span class="font-weight-bold">Told now:</span> {{ $who }}.
                                                {{ $valid }} of {{ $rows->count() }} {{ strtolower($parentLists[$list]) }} have a valid number{!! $valid < $rows->count() ? '<span class="text-danger">, '.($rows->count() - $valid).' without</span>' : '' !!}.
                                                <a href="#parents-{{ $list }}">See the names and numbers</a>
                                            </div>
                                        @endif
                                        <div class="border rounded bg-light p-2 mt-2 small preview" data-key="{{ $key }}">{{ $previews[$key] }}</div>
                                        @if($key === 'fee_reminder')
                                            <div class="border rounded bg-light p-2 mt-1 small">{{ $previews['fee_due'] }}</div>
                                        @endif
                                        @if($key === 'admitted_staff')
                                            <div class="mt-2 small">
                                                <div class="font-weight-bold mb-1">Roles to tell</div>
                                                @forelse($roles as $role)
                                                    <div class="custom-control custom-checkbox custom-control-inline">
                                                        <input type="checkbox" class="custom-control-input" id="role-{{ $loop->index }}" name="admitted_roles[]" value="{{ $role }}"
                                                               {{ in_array($role, (array) $settings['admitted_roles'], true) ? 'checked' : '' }} {{ $canEdit ? '' : 'disabled' }}>
                                                        <label class="custom-control-label" for="role-{{ $loop->index }}">{{ $role }}</label>
                                                    </div>
                                                @empty
                                                    <span class="text-muted">No staff roles yet.</span>
                                                @endforelse
                                                <div class="text-muted mt-1">
                                                    @if((array) $settings['admitted_roles'] === [])
                                                        No role ticked: nobody is told. If there is no "Second Master" or "Registrar" role yet, create it under Roles &amp; Permissions → Roles and give it to the right staff.
                                                    @elseif($admissionStaff->isEmpty())
                                                        Nobody in these roles has a phone on their staff record, so nobody is told yet.
                                                    @else
                                                        Told now: {{ $told($admissionStaff) }}.
                                                    @endif
                                                    @if($noPhone['admitted']->isNotEmpty())
                                                        <div class="text-danger">Not told, no valid mobile number on Staff → Edit: {{ $noPhone['admitted']->implode(', ') }}.</div>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                        @if($key === 'accountant_alert')
                                            <div class="mt-2 small">
                                                <div class="font-weight-bold mb-1">Told now, by bank <span class="font-weight-normal text-muted">(Staff → Edit → Fees bank and phone)</span></div>
                                                @foreach($bankStaff as $bank)
                                                    <div class="text-muted">
                                                        {{ $bank['bank'] }}:
                                                        @if($bank['told']->isEmpty())
                                                            nobody (no accountant or treasurer with a valid mobile number).
                                                        @else
                                                            {{ $told($bank['told']) }}{{ $bank['stand_in'] ? ', standing in as treasurer: no accountant of this bank has a valid number' : '' }}.
                                                        @endif
                                                        @if($bank['no_phone']->isNotEmpty())
                                                            <span class="text-danger">Not told, no valid mobile number on Staff → Edit: {{ $bank['no_phone']->implode(', ') }}.</span>
                                                        @endif
                                                    </div>
                                                @endforeach
                                                <label for="payment_numbers" class="font-weight-bold mb-1 d-block">Also tell <span class="font-weight-normal text-muted">(no ShulePRO account needed)</span></label>
                                                <textarea name="payment_numbers" id="payment_numbers" rows="2" class="form-control form-control-sm @error('payment_numbers') is-invalid @enderror"
                                                          placeholder="0713 000 000 Head of school" {{ $canEdit ? '' : 'disabled' }}>{{ old('payment_numbers', collect((array) $settings['payment_numbers'])->map(fn ($p) => trim(($p['phone'] ?? '').' '.($p['name'] ?? '')))->implode("\n")) }}</textarea>
                                                @error('payment_numbers')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                <div class="text-muted mt-1">One person per line: the phone, then the name. Up to 10. Each one costs an SMS for every website payment.</div>
                                                <div class="text-muted mt-1">
                                                    @if($paymentPeople->isEmpty())
                                                        Also told now: nobody.
                                                    @else
                                                        Also told now, for every website payment: {{ $told($paymentPeople) }}.
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                        @if($key === 'form_one_staff')
                                            <div class="mt-2 small">
                                                <div class="font-weight-bold mb-1">Roles to tell</div>
                                                @forelse($roles as $role)
                                                    <div class="custom-control custom-checkbox custom-control-inline">
                                                        <input type="checkbox" class="custom-control-input" id="f1role-{{ $loop->index }}" name="form_one_roles[]" value="{{ $role }}"
                                                               {{ in_array($role, (array) old('form_one_roles', (array) $settings['form_one_roles']), true) ? 'checked' : '' }} {{ $canEdit ? '' : 'disabled' }}>
                                                        <label class="custom-control-label" for="f1role-{{ $loop->index }}">{{ $role }}</label>
                                                    </div>
                                                @empty
                                                    <span class="text-muted">No staff roles yet.</span>
                                                @endforelse
                                                <label for="form_one_numbers" class="font-weight-bold mt-2 mb-1 d-block">Other people to tell <span class="font-weight-normal text-muted">(no ShulePRO account needed)</span></label>
                                                <textarea name="form_one_numbers" id="form_one_numbers" rows="2" class="form-control form-control-sm @error('form_one_numbers') is-invalid @enderror"
                                                          placeholder="0713 000 000 Head of school" {{ $canEdit ? '' : 'disabled' }}>{{ old('form_one_numbers', collect((array) $settings['form_one_numbers'])->map(fn ($p) => trim(($p['phone'] ?? '').' '.($p['name'] ?? '')))->implode("\n")) }}</textarea>
                                                @error('form_one_numbers')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                <div class="text-muted mt-1">One person per line: the phone, then the name. Up to 10.</div>
                                                <div class="text-muted mt-1">
                                                    @if($formOneStaff->isEmpty())
                                                        Nobody with a phone in these roles or in the list, so nobody is told yet.
                                                    @else
                                                        Told now: {{ $told($formOneStaff) }}.
                                                    @endif
                                                    @if($noPhone['form_one']->isNotEmpty())
                                                        <div class="text-danger">Not told, no valid mobile number on Staff → Edit: {{ $noPhone['form_one']->implode(', ') }}.</div>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                        @if($key === 'extras_staff')
                                            @php
                                                $extrasRoles = (array) old('extras_roles', (array) ($settings['extras_roles'] ?? $settings['form_one_roles']));
                                            @endphp
                                            <div class="mt-2 small">
                                                <div class="font-weight-bold mb-1">Roles to tell</div>
                                                @forelse($roles as $role)
                                                    <div class="custom-control custom-checkbox custom-control-inline">
                                                        <input type="checkbox" class="custom-control-input" id="xrole-{{ $loop->index }}" name="extras_roles[]" value="{{ $role }}"
                                                               {{ in_array($role, $extrasRoles, true) ? 'checked' : '' }} {{ $canEdit ? '' : 'disabled' }}>
                                                        <label class="custom-control-label" for="xrole-{{ $loop->index }}">{{ $role }}</label>
                                                    </div>
                                                @empty
                                                    <span class="text-muted">No staff roles yet.</span>
                                                @endforelse
                                                <label for="extras_numbers" class="font-weight-bold mt-2 mb-1 d-block">Other people to tell <span class="font-weight-normal text-muted">(no ShulePRO account needed)</span></label>
                                                <textarea name="extras_numbers" id="extras_numbers" rows="2" class="form-control form-control-sm @error('extras_numbers') is-invalid @enderror"
                                                          placeholder="0713 000 000 Head of school" {{ $canEdit ? '' : 'disabled' }}>{{ old('extras_numbers', collect((array) ($settings['extras_numbers'] ?? $settings['form_one_numbers']))->map(fn ($p) => trim(($p['phone'] ?? '').' '.($p['name'] ?? '')))->implode("\n")) }}</textarea>
                                                @error('extras_numbers')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                <div class="text-muted mt-1">One person per line: the phone, then the name. Up to 10.</div>
                                                <div class="text-muted mt-1">
                                                    @if($extrasStaff->isEmpty())
                                                        Nobody with a phone in these roles or in the list, so nobody is told yet.
                                                    @else
                                                        Told now: {{ $told($extrasStaff) }}.
                                                    @endif
                                                    @if($noPhone['extras']->isNotEmpty())
                                                        <div class="text-danger">Not told, no valid mobile number on Staff → Edit: {{ $noPhone['extras']->implode(', ') }}.</div>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                        @if($key === 'cleared_parent')
                                            <div class="mt-2 small text-muted">
                                                @if($clearedWaiting === 0)
                                                    No parent is waiting for this SMS.
                                                @elseif($settings['cleared_parent'])
                                                    {{ number_format($clearedWaiting) }} {{ $clearedWaiting === 1 ? 'parent is' : 'parents are' }} still to be told (about {{ number_format($clearedWaiting) }} SMS). They are being texted now, while ShulePRO is in use.
                                                @else
                                                    Switching this on texts {{ number_format($clearedWaiting) }} {{ $clearedWaiting === 1 ? 'parent' : 'parents' }} of students already cleared (about {{ number_format($clearedWaiting) }} SMS) straight away.
                                                @endif
                                                <div class="mt-1">
                                                    Students marked cleared for {{ $clearedReport['year'] ?? '—' }}: {{ number_format($clearedReport['marked']) }} ·
                                                    parents told: {{ number_format($clearedReport['told']) }} ·
                                                    SMS sent: {{ number_format($clearedReport['sent']) }}
                                                    @if($clearedReport['failed'] > 0)
                                                        · <span class="text-danger">not sent: {{ number_format($clearedReport['failed']) }}</span>
                                                    @endif
                                                </div>
                                                @if($clearedReport['waiting'] > 0 && $clearedReport['no_phone'] > 0)
                                                    <div class="text-warning">{{ number_format($clearedReport['no_phone']) }} of the waiting students have no valid parent phone, so they cannot be texted (add the guardian's phone).</div>
                                                @endif
                                                @if(! $clearedReport['configured'])
                                                    <div class="text-danger">SMS is not set up on this server (BEEM_API_KEY and BEEM_SECRET_KEY), so nothing can be sent.</div>
                                                @endif
                                                @if($clearedReport['last_error'])
                                                    <div class="text-danger">Last SMS not sent{{ $clearedReport['last_error_at'] ? ' ('.$clearedReport['last_error_at']->format('d/m H:i').')' : '' }}: {{ $clearedReport['last_error'] }}</div>
                                                @endif
                                            </div>
                                        @endif
                                        @if($key === 'cleared_staff')
                                            <div class="mt-2 small">
                                                <div class="font-weight-bold mb-1">Roles to tell</div>
                                                @forelse($roles as $role)
                                                    <div class="custom-control custom-checkbox custom-control-inline">
                                                        <input type="checkbox" class="custom-control-input" id="clrrole-{{ $loop->index }}" name="cleared_roles[]" value="{{ $role }}"
                                                               {{ in_array($role, (array) $settings['cleared_roles'], true) ? 'checked' : '' }} {{ $canEdit ? '' : 'disabled' }}>
                                                        <label class="custom-control-label" for="clrrole-{{ $loop->index }}">{{ $role }}</label>
                                                    </div>
                                                @empty
                                                    <span class="text-muted">No staff roles yet.</span>
                                                @endforelse
                                                <div class="text-muted mt-1">
                                                    @if((array) $settings['cleared_roles'] === [])
                                                        No role ticked: nobody is told. If there is no "Registrar" role yet, create it under Roles &amp; Permissions → Roles and give it to the registrar (Staff → edit).
                                                    @elseif($clearedStaff->isEmpty())
                                                        Nobody in these roles has a phone on their staff record, so nobody is told yet.
                                                    @else
                                                        Told: {{ $told($clearedStaff) }}.
                                                    @endif
                                                    @if($noPhone['cleared']->isNotEmpty())
                                                        <div class="text-danger">Not told, no valid mobile number on Staff → Edit: {{ $noPhone['cleared']->implode(', ') }}.</div>
                                                    @endif
                                                </div>
                                                <div class="form-inline mt-2">
                                                    <label class="mr-2" for="cleared_day">Send on</label>
                                                    <select name="cleared_day" id="cleared_day" class="form-control form-control-sm mr-2" {{ $canEdit ? '' : 'disabled' }}>
                                                        @foreach([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $n => $day)
                                                            <option value="{{ $n }}" {{ (int) $settings['cleared_day'] === $n ? 'selected' : '' }}>{{ $day }}</option>
                                                        @endforeach
                                                    </select>
                                                    <label class="mr-2" for="cleared_hour">from</label>
                                                    <select name="cleared_hour" id="cleared_hour" class="form-control form-control-sm" {{ $canEdit ? '' : 'disabled' }}>
                                                        @foreach(range(5, 20) as $hour)
                                                            <option value="{{ $hour }}" {{ (int) $settings['cleared_hour'] === $hour ? 'selected' : '' }}>{{ sprintf('%02d:00', $hour) }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                            </div>
                                        @endif
                                        @if($key === 'weekly_summary')
                                            <div class="mt-2 small">
                                                <div class="font-weight-bold mb-1">Roles to tell</div>
                                                @forelse($roles as $role)
                                                    <div class="custom-control custom-checkbox custom-control-inline">
                                                        <input type="checkbox" class="custom-control-input" id="sumrole-{{ $loop->index }}" name="summary_roles[]" value="{{ $role }}"
                                                               {{ in_array($role, (array) $settings['summary_roles'], true) ? 'checked' : '' }} {{ $canEdit ? '' : 'disabled' }}>
                                                        <label class="custom-control-label" for="sumrole-{{ $loop->index }}">{{ $role }}</label>
                                                    </div>
                                                @empty
                                                    <span class="text-muted">No staff roles yet.</span>
                                                @endforelse
                                                <div class="text-muted mt-1">
                                                    @if((array) $settings['summary_roles'] === [])
                                                        No role ticked: nobody is told.
                                                    @elseif($summaryStaff->isEmpty())
                                                        Nobody in these roles has a phone on their staff record, so nobody is told yet.
                                                    @else
                                                        Told every week ({{ $summaryStaff->count() }} SMS a week): {{ $told($summaryStaff) }}.
                                                    @endif
                                                    @if($noPhone['summary']->isNotEmpty())
                                                        <div class="text-danger">Not told, no valid mobile number on Staff → Edit: {{ $noPhone['summary']->implode(', ') }}.</div>
                                                    @endif
                                                </div>
                                                @php
                                                    $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
                                                @endphp
                                                <div class="form-inline mt-2">
                                                    <label class="mr-2" for="summary_day">Send on</label>
                                                    <select name="summary_day" id="summary_day" class="form-control form-control-sm mr-2" {{ $canEdit ? '' : 'disabled' }}>
                                                        @foreach($days as $n => $day)
                                                            <option value="{{ $n }}" {{ (int) $settings['summary_day'] === $n ? 'selected' : '' }}>{{ $day }}</option>
                                                        @endforeach
                                                    </select>
                                                    <label class="mr-2" for="summary_hour">from</label>
                                                    <select name="summary_hour" id="summary_hour" class="form-control form-control-sm" {{ $canEdit ? '' : 'disabled' }}>
                                                        @foreach(range(5, 20) as $hour)
                                                            <option value="{{ $hour }}" {{ (int) $settings['summary_hour'] === $hour ? 'selected' : '' }}>{{ sprintf('%02d:00', $hour) }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                @if($canEdit)
                                                    <button type="submit" class="btn btn-sm btn-outline-primary mt-2"
                                                            formaction="{{ route('sms.automatic.summary') }}"
                                                            onclick="return confirm('Send this week\'s summary now to the staff in the roles saved? Each SMS is paid for.')">
                                                        <i class="fas fa-paper-plane mr-1"></i>Send this week's summary now
                                                    </button>
                                                    <div class="text-muted mt-1">Uses the roles saved: save first if you changed them. Each person gets it once a week.</div>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </li>
                        @endforeach
                        </ul>
                    </div>
                </div>

                <div class="card card-outline card-secondary">
                    <div class="card-header"><h3 class="card-title">Parents' numbers</h3></div>
                    <div class="card-body small">
                        <p class="text-muted mb-2">Parent SMS go to the guardian's phone on the student's record (Students → Edit, or the guardian's page). Parents without a valid mobile number are listed first: they get no SMS until it is added.</p>
                        @foreach($parentLists as $list => $title)
                            @php
                                $rows = $parentNumbers[$list];
                                $missing = $rows->whereNull('phone')->count();
                            @endphp
                            <details id="parents-{{ $list }}" class="mb-2">
                                <summary class="font-weight-bold">{{ $title }}: {{ $rows->count() - $missing }} of {{ $rows->count() }} parents can be texted{!! $missing ? '<span class="text-danger">, '.$missing.' without a valid number</span>' : '' !!}</summary>
                                @if($rows->isEmpty())
                                    <div class="text-muted mt-1">None.</div>
                                @else
                                    <div class="table-responsive mt-2" style="max-height: 420px; overflow-y: auto;">
                                        <table class="table table-sm table-striped mb-0">
                                            <thead><tr><th>Student</th><th>Class</th><th>Parent</th><th>Number texted</th></tr></thead>
                                            <tbody>
                                            @foreach($rows as $row)
                                                <tr>
                                                    <td>{{ $row['student'] }} <span class="text-muted">{{ $row['ref'] }}</span></td>
                                                    <td>{{ $row['class'] ?? '–' }}</td>
                                                    <td>{{ $row['parent'] ?? 'No guardian' }}</td>
                                                    <td>{!! $row['phone'] ? e($row['phone']) : '<span class="text-danger">No valid number</span>' !!}</td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </details>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="card card-outline card-primary">
                    <div class="card-header"><h3 class="card-title">Message options</h3></div>
                    <div class="card-body">
                        <div class="form-group">
                            <label for="language">Language</label>
                            <select name="language" id="language" class="form-control" {{ $canEdit ? '' : 'disabled' }}>
                                <option value="sw" {{ $settings['language'] === 'sw' ? 'selected' : '' }}>Kiswahili</option>
                                <option value="en" {{ $settings['language'] === 'en' ? 'selected' : '' }}>English</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="signature">Sign messages as</label>
                            <input type="text" name="signature" id="signature" maxlength="30" class="form-control"
                                   value="{{ old('signature', $settings['signature']) }}" placeholder="{{ $school->name }}" {{ $canEdit ? '' : 'disabled' }}>
                            <small class="form-text text-muted">A short school name keeps each message to one SMS, e.g. "Kitungwa Sec".</small>
                        </div>
                        <div class="form-group">
                            <label for="sender_id">Sender name</label>
                            <input type="text" name="sender_id" id="sender_id" maxlength="11" class="form-control"
                                   value="{{ old('sender_id', $settings['sender_id']) }}" placeholder="{{ config('services.beem.sender_id') }}" {{ $canEdit ? '' : 'disabled' }}>
                            <small class="form-text text-muted">The name parents see as the sender, e.g. "KASS". It must show <b>Active</b> under Sender IDs on the same Beem account as this server's keys. Leave empty for the server's default.</small>
                        </div>
                        <div class="form-group">
                            <label for="reminder_days">Send fee reminders</label>
                            <select name="reminder_days" id="reminder_days" class="form-control" {{ $canEdit ? '' : 'disabled' }}>
                                @foreach([1, 2, 3, 5, 7, 14] as $d)
                                    <option value="{{ $d }}" {{ (int) $settings['reminder_days'] === $d ? 'selected' : '' }}>{{ $d }} {{ $d === 1 ? 'day' : 'days' }} before the due date</option>
                                @endforeach
                            </select>
                        </div>
                        <p class="text-muted small mb-0">
                            <i class="fas fa-info-circle mr-1"></i>Each SMS is paid for from the school's SMS balance. Messages longer than
                            160 characters count as two. Parents without a valid phone number are skipped and shown in Sent Messages.
                        </p>
                        <p class="text-muted small mb-0 mt-2">
                            <i class="fas fa-file-invoice-dollar mr-1"></i>To text parents their fee balance, use
                            <a href="{{ route('sms.balances') }}">SMS → Fee Balances</a>.
                        </p>
                    </div>
                    <div class="card-footer">
                        @if($canEdit)
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save settings</button>
                        @else
                            <span class="text-muted small">Only the head of school or an admin can change these settings.</span>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>
@stop

@section('js')
<script>
// Show each sample message's length so long ones (two SMS) are obvious.
document.querySelectorAll('.preview, .preview + .border').forEach(function (el) {
    var n = el.textContent.trim().length, parts = n <= 160 ? 1 : Math.ceil(n / 153);
    var tag = document.createElement('div');
    tag.className = 'text-right text-muted mt-1';
    tag.style.fontSize = '.75rem';
    tag.textContent = n + ' characters · ' + parts + ' SMS';
    el.appendChild(tag);
});
</script>
@stop
