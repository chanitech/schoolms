@extends('adminlte::page')

@section('title', 'Form One registrations')

@section('content_header')
    <h1><i class="fas fa-user-plus"></i> Form One registrations {{ $year }}</h1>
@stop

@section('content')
    @include('partials.flash')

    @if (empty($fees['fees']))
        <div class="alert alert-warning">
            <h5 class="mb-1"><i class="fas fa-exclamation-triangle"></i> No Form One fees for {{ $year }} yet</h5>
            The school website cannot send its Form One registrations here until they exist. Create each fee under
            <a href="{{ route('finance.bills.create') }}" class="text-dark"><strong>Fees &amp; Payments → Class Bills → Create</strong></a>:
            class Form One, academic year {{ $fees['session'] ?? $year }}, tick <strong>"Form One fee for new students of this academic year"</strong>
            and choose the term (for example "School Fees Term 1" first term, "School Fees Term 2" second term).
            Then, on the website, the super administrator opens Admin → Form One in ShulePRO and switches on, which moves the website's bills here.
            @unless ($fees['session'])
                <br>There is no academic year named {{ $year }} yet: create it first under Academic Sessions.
            @endunless
        </div>
    @endif

    <div class="row">
        <div class="col-sm-4 col-12">
            <a href="{{ request()->fullUrlWithQuery(['status' => 'registered', 'page' => null]) }}" class="info-box mb-3 text-dark {{ $status === 'registered' ? 'bg-warning' : '' }}">
                <span class="info-box-icon"><i class="fas fa-user-clock"></i></span>
                <div class="info-box-content"><span class="info-box-text">Not admitted yet</span><span class="info-box-number">{{ (int) $counts->registered }}</span></div>
            </a>
        </div>
        <div class="col-sm-4 col-12">
            <a href="{{ request()->fullUrlWithQuery(['status' => 'admitted', 'page' => null]) }}" class="info-box mb-3 text-dark {{ $status === 'admitted' ? 'bg-success' : '' }}">
                <span class="info-box-icon"><i class="fas fa-user-check"></i></span>
                <div class="info-box-content"><span class="info-box-text">Admitted</span><span class="info-box-number">{{ (int) $counts->admitted }}</span></div>
            </a>
        </div>
        <div class="col-sm-4 col-12">
            <a href="{{ request()->fullUrlWithQuery(['status' => 'all', 'page' => null]) }}" class="info-box mb-3 text-dark {{ $status === 'all' ? 'bg-info' : '' }}">
                <span class="info-box-icon"><i class="fas fa-users"></i></span>
                <div class="info-box-content"><span class="info-box-text">All registrations</span><span class="info-box-number">{{ (int) $counts->total }}</span></div>
            </a>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <form method="GET" class="form-row align-items-end">
                <input type="hidden" name="status" value="{{ $status }}">
                <div class="col-md-2 col-6 mb-2">
                    <label class="small mb-0">Intake year</label>
                    <select name="year" class="form-control form-control-sm" onchange="this.form.submit()">
                        @foreach($years->isEmpty() ? collect([$year]) : $years as $y)
                            <option value="{{ $y }}" @selected($y == $year)>{{ $y }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-6 mb-2">
                    <label class="small mb-0">Payments</label>
                    <select name="paid" class="form-control form-control-sm" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="waiting" @selected(request('paid') === 'waiting')>Waiting for the accountant</option>
                        <option value="full" @selected(request('paid') === 'full')>Paid in full</option>
                    </select>
                </div>
                <div class="col-md-5 col-12 mb-2">
                    <label class="small mb-0">Search</label>
                    <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" placeholder="Name, bill reference, admission number or parent's phone">
                </div>
                <div class="col-md-3 col-12 mb-2">
                    <button class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Search</button>
                    @if(request()->hasAny(['search', 'paid']))
                        <a href="{{ route('form-one.registrations.index', ['year' => $year, 'status' => $status]) }}" class="btn btn-link btn-sm">Clear</a>
                    @endif
                </div>
            </form>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Bill reference</th>
                            <th>Student</th>
                            <th>Parent / custodian</th>
                            <th class="text-right">Bill (TZS)</th>
                            <th class="text-right">Balance</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($registrations as $r)
                            <tr>
                                <td class="text-nowrap"><a href="{{ route('form-one.registrations.show', $r->id) }}">{{ $r->form_one_reference }}</a></td>
                                <td>
                                    {{ $r->full_name }}
                                    <div class="small text-muted">{{ $r->gender_label }}@if($r->registration['fee_plan'] ?? null) · {{ ($r->registration['fee_plan'] ?? null) === 'term1' ? 'First term' : 'Whole year' }}@endif</div>
                                </td>
                                <td>
                                    {{ $r->registration['custodian']['name'] ?? trim(($r->guardian?->first_name ?? '').' '.($r->guardian?->last_name ?? '')) }}
                                    <div class="small text-muted">{{ $r->guardian?->phone ?? ($r->registration['custodian']['phone'] ?? '') }}</div>
                                </td>
                                <td class="text-right">{{ number_format((float) $r->billed) }}</td>
                                <td class="text-right">
                                    @if((float) $r->billed > 0 && (float) $r->owing <= 0)
                                        <span class="badge badge-success">Paid in full</span>
                                    @else
                                        {{ number_format((float) $r->owing) }}
                                    @endif
                                    @if($r->waiting)
                                        <div><span class="badge badge-warning">{{ $r->waiting }} to verify</span></div>
                                    @endif
                                </td>
                                <td>
                                    @if($r->isRegistration())
                                        <span class="badge badge-warning">Registered</span>
                                    @else
                                        <span class="badge badge-success">Admitted</span>
                                        <div class="small text-muted">{{ $r->admission_no }} · {{ $r->class?->name }}</div>
                                    @endif
                                </td>
                                <td class="text-right text-nowrap">
                                    <a href="{{ route('form-one.registrations.show', $r->id) }}" class="btn btn-xs btn-outline-primary">Open</a>
                                    @if($r->isRegistration())
                                        @can('edit students')
                                            <a href="{{ route('form-one.registrations.admit', $r->id) }}" class="btn btn-xs btn-success">Admit</a>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-4">
                                No Form One registrations here yet. Parents register on the school website; each joining form appears here with its bill.
                            </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if($registrations->hasPages())
            <div class="card-footer">{{ $registrations->links() }}</div>
        @endif
    </div>

    <p class="text-muted small">
        Registered students are kept out of the class lists, attendance and results until they are admitted.
        Their bills and payments are under Fees &amp; Payments like every student's: Form One fees are class bills
        marked "Form One fee for new students" (Class Bills → Create), and parents' bank payments wait on
        Verify/Flag Payments for the bank's accountant.
    </p>
@stop
