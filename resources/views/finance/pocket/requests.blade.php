@extends('adminlte::page')

@section('title', 'Parents\' Pocket Money')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center">
        <h1 class="m-0 text-dark"><i class="fas fa-hand-holding-usd mr-2"></i>Parents' Pocket Money</h1>
        @can('manage pocket money')
            <a href="{{ route('finance.pocket.transactions.create') }}" class="btn btn-success btn-sm"><i class="fas fa-plus"></i> Record pocket money myself</a>
        @endcan
    </div>
@stop

@section('content')
<div class="container-fluid">
    <p class="text-muted">
        Parents tell the school here about pocket money they paid into a school bank account or will hand to the cashier, on the school website.
        Check the bank statement or the cash, then approve the amount received: it is added to the student's pocket money.
        Reject a notice when no money came; the parent sees your reason on the website.
    </p>

    @foreach(['success' => 'success', 'error' => 'danger'] as $key => $class)
        @if(session($key))
            <div class="alert alert-{{ $class }}">{{ session($key) }}</div>
        @endif
    @endforeach
    @if($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <ul class="nav nav-tabs mb-3">
        @foreach(['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $key => $label)
            <li class="nav-item">
                <a class="nav-link {{ $status === $key ? 'active' : '' }}" href="{{ route('finance.pocket.requests.index', ['status' => $key]) }}">
                    {{ $label }} <span class="badge {{ $key === 'pending' && ($counts[$key] ?? 0) ? 'badge-warning' : 'badge-light' }}">{{ $counts[$key] ?? 0 }}</span>
                </a>
            </li>
        @endforeach
    </ul>

    <div class="card card-outline card-primary shadow-sm">
        <div class="card-body p-0">
            @if($requests->count())
            <div class="table-responsive">
                <table class="table table-bordered table-hover mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th>Sent</th>
                            <th>Student</th>
                            <th class="text-right">Amount (TZS)</th>
                            <th>Paid</th>
                            <th>Parent's note</th>
                            @if($status === 'pending')
                                <th style="min-width: 320px">Action</th>
                            @else
                                <th>{{ $status === 'approved' ? 'Approved' : 'Rejected' }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($requests as $notice)
                        <tr>
                            <td class="text-nowrap">{{ $notice->created_at?->format('d M Y') }}</td>
                            <td>
                                @if($notice->student)
                                    {{ $notice->student->full_name }}
                                    <div class="small text-muted">{{ $notice->student->admission_no }} · {{ $notice->student->schoolClass->name ?? '—' }}</div>
                                    @if($status === 'pending')
                                        <div class="small">Pocket money now: TZS {{ number_format($balances[$notice->student_id] ?? 0) }}</div>
                                    @endif
                                @else
                                    {{ $notice->student_name }}
                                    <div class="small"><span class="badge badge-info">Form One</span> <span class="text-muted">website bill {{ $notice->form_one_reference }}</span></div>
                                @endif
                            </td>
                            <td class="text-right text-nowrap">
                                {{ number_format((float) $notice->amount) }}
                                @if($notice->amount_received !== null && (float) $notice->amount_received !== (float) $notice->amount)
                                    <div class="small text-muted">received {{ number_format((float) $notice->amount_received) }}</div>
                                @endif
                            </td>
                            <td>
                                <strong>{{ $notice->methodName() }}</strong>
                                @if($notice->reference)<div class="small">Ref: {{ $notice->reference }}</div>@endif
                                <div class="small text-muted">
                                    {{ $notice->method === 'cash' ? 'To hand in' : 'Paid' }} {{ $notice->paid_on?->format('d M Y') }}
                                    @if($notice->payer_name || $notice->payer_phone)· {{ $notice->payer_name }} {{ $notice->payer_phone }}@endif
                                </div>
                            </td>
                            <td class="small">{{ $notice->note ?: '—' }}</td>
                            @if($status === 'pending')
                                <td>
                                    @can('manage pocket money')
                                    <form method="POST" action="{{ route('finance.pocket.requests.approve', $notice) }}" class="pocket-approve">
                                        @csrf
                                        @unless($notice->student_id)
                                            @php($pick = $suggested[$notice->id] ?? null)
                                            <div class="form-row mb-1">
                                                <div class="col">
                                                    <select class="form-control form-control-sm pocket-class" aria-label="Class">
                                                        <option value="">Class…</option>
                                                        @foreach($classes as $class)
                                                            <option value="{{ $class->id }}" @selected($pick && $pick->class_id === $class->id)>{{ $class->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="col">
                                                    <select name="student_id" class="form-control form-control-sm pocket-student" aria-label="Student" required data-selected="{{ $pick?->id }}">
                                                        <option value="">Student…</option>
                                                    </select>
                                                </div>
                                            </div>
                                            @if($pick)
                                                <div class="small text-success mb-1"><i class="fas fa-magic"></i> Name matches {{ $pick->first_name }} {{ $pick->last_name }}: check before approving.</div>
                                            @else
                                                <div class="small text-muted mb-1">Approve once the student is in ShulePRO.</div>
                                            @endif
                                        @endunless
                                        <div class="input-group input-group-sm">
                                            <div class="input-group-prepend"><span class="input-group-text">Received TZS</span></div>
                                            <input type="number" name="amount_received" class="form-control" min="1" step="1" value="{{ (int) $notice->amount }}" required>
                                            <div class="input-group-append">
                                                <button class="btn btn-success"><i class="fas fa-check"></i> Approve</button>
                                                <button type="button" class="btn btn-outline-danger pocket-reject" data-action="{{ route('finance.pocket.requests.reject', $notice) }}"><i class="fas fa-times"></i> Reject</button>
                                            </div>
                                        </div>
                                    </form>
                                    @else
                                        <span class="text-muted small">Waiting for the cashier</span>
                                    @endcan
                                </td>
                            @else
                                <td class="small">
                                    {{ $notice->reviewer->name ?? '—' }}<br>
                                    <span class="text-muted">{{ $notice->reviewed_at?->format('d M Y H:i') }}</span>
                                    @if($notice->review_note)<div>Reason: {{ $notice->review_note }}</div>@endif
                                    @if($notice->pocket_transaction_id)
                                        <div><a href="{{ route('finance.pocket.transactions.show', $notice->pocket_transaction_id) }}">Receipt</a></div>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-2">{{ $requests->links() }}</div>
            @else
                <div class="alert alert-info m-3 mb-3"><i class="fas fa-info-circle"></i>
                    {{ $status === 'pending' ? 'No pocket money waiting for the cashier.' : 'Nothing here yet.' }}
                </div>
            @endif
        </div>
    </div>
</div>

<div class="modal fade" id="rejectModal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <form id="rejectForm" method="POST" class="modal-content">
            @csrf
            <div class="modal-header"><h5 class="modal-title">Reject this notice</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <label for="review_note">Reason the parent will see</label>
                <textarea name="review_note" id="review_note" rows="3" maxlength="300" class="form-control" placeholder="e.g. No money with this reference on the bank statement."></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button class="btn btn-danger">Reject</button>
            </div>
        </form>
    </div>
</div>
@stop

@section('js')
<script>
    const pocketStudents = @json($studentsByClass);
    document.querySelectorAll('.pocket-approve').forEach(function (form) {
        const classSelect = form.querySelector('.pocket-class');
        const studentSelect = form.querySelector('.pocket-student');
        if (!classSelect) return;
        const fill = function () {
            const chosen = studentSelect.value || studentSelect.dataset.selected;
            studentSelect.innerHTML = '<option value="">Student…</option>';
            (pocketStudents[classSelect.value] || []).forEach(function (s) {
                const option = new Option(s.name, s.id, false, String(s.id) === String(chosen));
                studentSelect.add(option);
            });
        };
        classSelect.addEventListener('change', function () { studentSelect.dataset.selected = ''; fill(); });
        fill();
    });
    document.querySelectorAll('.pocket-reject').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById('rejectForm').action = button.dataset.action;
            $('#rejectModal').modal('show');
        });
    });
</script>
@stop
