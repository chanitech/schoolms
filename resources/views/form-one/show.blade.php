@extends('adminlte::page')

@php
    $reg = (array) $student->registration;
    $totals = $summary['totals'];
    $planName = ['term1' => 'First term only', 'annual' => 'Whole year'][$reg['fee_plan'] ?? ''] ?? 'Every fee';
    $line = fn ($label, $value) => $value ? '<dt class="col-sm-5">'.e($label).'</dt><dd class="col-sm-7">'.e($value).'</dd>' : '';
@endphp

@section('title', 'Form One · '.$student->full_name)

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center">
        <h1 class="mb-2"><i class="fas fa-user-plus"></i> {{ $student->full_name }}</h1>
        <div class="mb-2">
            <a href="{{ route('form-one.registrations.index', ['year' => $reg['intake_year'] ?? null]) }}" class="btn btn-sm btn-outline-secondary"><i class="fas fa-arrow-left"></i> Registrations</a>
            @can('edit students')
                <a href="{{ route('form-one.registrations.edit', $student->id) }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-pen"></i> Edit details</a>
                @if($student->isRegistration())
                    <a href="{{ route('form-one.registrations.admit', $student->id) }}" class="btn btn-sm btn-success"><i class="fas fa-user-check"></i> Admit</a>
                @endif
            @endcan
            @if(! $student->isRegistration())
                <a href="{{ route('students.show', $student->id) }}" class="btn btn-sm btn-outline-success">Student profile</a>
            @endif
        </div>
    </div>
@stop

@section('content')
    @include('partials.flash')

    <div class="row">
        <div class="col-lg-4">
            <div class="card card-outline {{ $student->isRegistration() ? 'card-warning' : 'card-success' }}">
                <div class="card-body">
                    <p class="mb-1">
                        @if($student->isRegistration())
                            <span class="badge badge-warning">Registered, not admitted yet</span>
                        @else
                            <span class="badge badge-success">Admitted</span> {{ $student->admission_no }} · {{ $student->class?->name }}
                        @endif
                    </p>
                    <dl class="row mb-0 small">
                        {!! $line('Bill reference', $student->form_one_reference) !!}
                        {!! $line('Intake year', $reg['intake_year'] ?? null) !!}
                        {!! $line('Fees', $planName) !!}
                        {!! $line('Gender', $student->gender_label) !!}
                        {!! $line('Date of birth', $student->date_of_birth ? \Carbon\Carbon::parse($student->date_of_birth)->format('d M Y') : 'Not given (asked when admitting)') !!}
                        {!! $line('Place of birth', $reg['birth_region'] ?? null) !!}
                        {!! $line('Religion', $reg['religion'] ?? null) !!}
                        {!! $line('Registered on', ! empty($reg['submitted_at']) ? \Carbon\Carbon::parse($reg['submitted_at'])->format('d M Y H:i') : $student->created_at?->format('d M Y H:i')) !!}
                        {!! $line('Parent\'s language', ['sw' => 'Kiswahili', 'en' => 'English'][$reg['language'] ?? ''] ?? null) !!}
                        {!! $line('Details corrected by', ! empty($reg['edited_by']) ? $reg['edited_by'].' ('.substr($reg['edited_at'] ?? '', 0, 10).')' : null) !!}
                    </dl>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-users"></i> Family</h3></div>
                <div class="card-body small">
                    <h6 class="text-muted text-uppercase small">Custodian (finds the bill)</h6>
                    <dl class="row mb-2">
                        {!! $line('Name', $reg['custodian']['name'] ?? null) !!}
                        {!! $line('Relationship', $reg['custodian']['relationship'] ?? null) !!}
                        {!! $line('Phone', $reg['custodian']['phone'] ?? $student->guardian?->phone) !!}
                        {!! $line('Email', $reg['custodian']['email'] ?? null) !!}
                    </dl>
                    @foreach(['father' => 'Father', 'mother' => 'Mother'] as $key => $label)
                        @if(! empty($reg[$key]))
                            <h6 class="text-muted text-uppercase small">{{ $label }}</h6>
                            <dl class="row mb-2">
                                {!! $line('Name', $reg[$key]['name'] ?? null) !!}
                                {!! $line('Phone', $reg[$key]['phone'] ?? null) !!}
                                {!! $line('Occupation', $reg[$key]['occupation'] ?? null) !!}
                            </dl>
                        @endif
                    @endforeach
                    @if(! empty($reg['address']))
                        <h6 class="text-muted text-uppercase small">Home address</h6>
                        <p class="mb-2">{{ collect([$reg['address']['street'] ?? null, $reg['address']['district'] ?? null, $reg['address']['region'] ?? null])->filter()->implode(', ') }}@if(! empty($reg['address']['po_box'])), P.O. Box {{ $reg['address']['po_box'] }}@endif</p>
                    @endif
                    @if(! empty($reg['previous']))
                        <h6 class="text-muted text-uppercase small">Asked on older forms</h6>
                        <dl class="row mb-2">
                            @foreach($reg['previous'] as $label => $value)
                                {!! $line(ucfirst(str_replace('_', ' ', $label)), $value) !!}
                            @endforeach
                        </dl>
                    @endif
                    @if(! empty($reg['notes']))
                        <h6 class="text-muted text-uppercase small">Notes</h6>
                        <p class="mb-0" style="white-space: pre-line">{{ $reg['notes'] }}</p>
                    @endif
                    @if($student->guardian)
                        <p class="mb-0 mt-2"><a href="{{ route('guardians.show', $student->guardian) }}">Guardian in ShulePRO: {{ $student->guardian->first_name }} {{ $student->guardian->last_name }}</a></p>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="row">
                <div class="col-sm-4"><div class="small-box bg-light"><div class="inner"><h4>{{ number_format($totals['billed']) }}</h4><p>Bill (TZS)</p></div></div></div>
                <div class="col-sm-4"><div class="small-box bg-light"><div class="inner"><h4>{{ number_format($totals['paid']) }}</h4><p>Paid and verified</p></div></div></div>
                <div class="col-sm-4"><div class="small-box {{ $totals['billed'] > 0 && $totals['balance'] <= 0 ? 'bg-success' : 'bg-warning' }}"><div class="inner"><h4>{{ number_format($totals['balance']) }}</h4><p>{{ $totals['billed'] > 0 && $totals['balance'] <= 0 ? 'Paid in full' : 'Balance' }}</p></div></div></div>
            </div>
            @if($totals['awaiting_verification'] > 0)
                <div class="alert alert-warning py-2">
                    <i class="fas fa-hourglass-half"></i> TZS {{ number_format($totals['awaiting_verification']) }} recorded by the parent waits for the bank's accountant on
                    <a href="{{ route('finance.payments.review') }}">Verify/Flag Payments</a>.
                </div>
            @endif

            <div class="card">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-file-invoice"></i> Bill</h3></div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Item</th><th class="text-right">Amount</th><th class="text-right">Paid</th><th class="text-right">Balance</th></tr></thead>
                        <tbody>
                            @forelse($summary['bills'] as $b)
                                <tr>
                                    <td>
                                        {{ $b['title'] }}
                                        @if($b['category'] === 'bus' && ! empty($b['details']['route_name']))
                                            <div class="small text-muted">{{ $b['details']['route_name'] }} · {{ $b['details']['plan_label'] ?? '' }}</div>
                                        @elseif($b['category'] === 'shop' && ! empty($b['details']['items']))
                                            <div class="small text-muted">{{ collect($b['details']['items'])->map(fn ($i) => ($i['quantity'] ?? 1).' × '.($i['name'] ?? ''))->implode(', ') }}</div>
                                        @endif
                                    </td>
                                    <td class="text-right">{{ number_format($b['total']) }}</td>
                                    <td class="text-right">{{ number_format($b['paid']) }}</td>
                                    <td class="text-right">{{ number_format($b['balance']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted text-center py-3">No bills yet. Add the year's Form One fees under Fees &amp; Payments → Class Bills → Create, ticking "Form One fee for new students".</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3 class="card-title"><i class="fas fa-money-check-alt"></i> Payments</h3></div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Date</th><th>Bank</th><th>Reference</th><th class="text-right">Amount</th><th>State</th></tr></thead>
                        <tbody>
                            @forelse($payments as $p)
                                <tr>
                                    <td class="text-nowrap">{{ $p->payment_date?->format('d M Y') }}</td>
                                    <td>{{ \App\Support\FeeBanks::name($p->bank) ?? $p->payment_method }}</td>
                                    <td>
                                        {{ $p->reference }}
                                        @if($p->slip_url)
                                            <a href="{{ $p->slip_url }}" target="_blank" rel="noopener" class="small ml-1"><i class="fas fa-paperclip"></i> slip</a>
                                        @endif
                                        @if($p->note)
                                            <div class="small text-muted">{{ \Illuminate\Support\Str::limit($p->note, 160) }}</div>
                                        @endif
                                    </td>
                                    <td class="text-right">{{ number_format((float) $p->amount) }}</td>
                                    <td>
                                        @if($p->status === 'flagged' && ! $p->applied)
                                            <span class="badge badge-danger">Not accepted</span>
                                        @elseif($p->source === \App\Services\FeeAccount::SOURCE_WEBSITE && ! $p->applied)
                                            <span class="badge badge-warning">Waiting for the accountant</span>
                                        @else
                                            <span class="badge badge-success">Verified</span>
                                            @if($p->verifiedBy)<div class="small text-muted">{{ $p->verifiedBy->name }}</div>@endif
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-muted text-center py-3">No payments yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            @if(! empty($reg['bill_url']))
                <p class="small text-muted"><i class="fas fa-link"></i> The parent's bill on the school website: <a href="{{ $reg['bill_url'] }}" target="_blank" rel="noopener">open</a> (private link: do not share it).</p>
            @endif

            @can('delete students')
                <div class="card card-outline card-danger mt-4">
                    <div class="card-header"><h3 class="card-title"><i class="fas fa-trash"></i> Delete this registration</h3></div>
                    <div class="card-body">
                        <p class="mb-2">
                            Only for a registration made by mistake or for a test.
                            @if($payments->isNotEmpty())
                                It deletes the student's bills and <strong>all {{ $payments->count() }} {{ $payments->count() === 1 ? 'payment' : 'payments' }} (TZS {{ number_format((float) $payments->sum('amount')) }}), verified ones too</strong>.
                            @else
                                It deletes the student's bills.
                            @endif
                            @if(! $student->isRegistration() && $student->admission_no)
                                Admission number {{ $student->admission_no }} is freed for the next student.
                            @endif
                            The school website removes its copy of the bill the next time it is opened. This cannot be undone.
                        </p>
                        <form method="POST" action="{{ route('form-one.registrations.destroy', $student->id) }}" class="form-inline" onsubmit="return confirm('Delete registration {{ $student->form_one_reference }} and everything paid on it?')">
                            @csrf
                            @method('DELETE')
                            <label class="mr-2" for="confirm_reference">Type <strong class="mx-1">{{ $student->form_one_reference }}</strong> to confirm:</label>
                            <input type="text" name="confirm_reference" id="confirm_reference" class="form-control mr-2 @error('confirm_reference') is-invalid @enderror" autocomplete="off" required>
                            <button class="btn btn-danger"><i class="fas fa-trash"></i> Delete</button>
                            @error('confirm_reference')<div class="invalid-feedback d-block w-100">{{ $message }}</div>@enderror
                        </form>
                    </div>
                </div>
            @endcan
        </div>
    </div>
@stop
