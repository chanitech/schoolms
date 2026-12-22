@extends('adminlte::page')

@section('title', 'Student Bills')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center">
        <h1 class="m-0 text-dark"><i class="fas fa-file-invoice-dollar"></i> Student Bills</h1>
        @can('create student bills')
        <a href="{{ route('finance.student-bills.create') }}" class="btn btn-primary">
            <i class="fas fa-plus"></i> Create Bill
        </a>
        @endcan
    </div>
@stop

@section('content')
<div class="container-fluid">
    <div class="card card-outline card-primary shadow">
        <div class="card-body">

            {{-- Flash messages --}}
            @if(session('success'))
                <div class="alert alert-success alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    {{ session('success') }}
                </div>
            @endif
            @if(session('error'))
                <div class="alert alert-danger alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert" aria-hidden="true">×</button>
                    {{ session('error') }}
                </div>
            @endif

            <form method="GET" action="{{ route('finance.student-bills.index') }}" class="form-row align-items-end mb-3">
                <div class="col-md-4 mb-2">
                    <label class="small mb-1" for="q">Student name or admission no.</label>
                    <input type="text" name="q" id="q" value="{{ $filters['q'] ?? '' }}" class="form-control" placeholder="e.g. 0164 or a name">
                </div>
                <div class="col-md-3 mb-2">
                    <label class="small mb-1" for="class_id">Class</label>
                    <select name="class_id" id="class_id" class="form-control">
                        <option value="">All classes</option>
                        @foreach($classes as $class)
                            <option value="{{ $class->id }}" @selected((string) ($filters['class_id'] ?? '') === (string) $class->id)>{{ $class->name }}{{ $class->section ? ' '.$class->section : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3 mb-2">
                    <label class="small mb-1" for="status">Status</label>
                    <select name="status" id="status" class="form-control">
                        <option value="">Any status</option>
                        @foreach(['unpaid' => 'Unpaid', 'partial' => 'Partly paid', 'paid' => 'Paid', 'overpaid' => 'Credit (overpaid)'] as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 mb-2">
                    <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-search"></i> Show</button>
                </div>
            </form>

            <p class="mb-2">
                <strong>{{ number_format($totals->bills) }}</strong> bills:
                billed TZS {{ number_format($totals->billed) }},
                paid TZS {{ number_format($totals->paid) }},
                balance TZS {{ number_format($totals->balance) }}.
                <span class="text-muted">A credit (paid in advance) is a negative amount.</span>
            </p>

            <div class="table-responsive">
                <table class="table table-bordered table-hover table-sm" id="student-bills-table">
                    <thead class="thead-light">
                        <tr>
                            <th>#</th>
                            <th>Adm. no.</th>
                            <th>Student</th>
                            <th>Class</th>
                            <th>Bill</th>
                            <th class="text-right">Total (TZS)</th>
                            <th class="text-right">Paid (TZS)</th>
                            <th class="text-right">Balance (TZS)</th>
                            <th>Status</th>
                            <th>Due Date</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($studentBills as $bill)
                            <tr>
                                <td>{{ $studentBills->firstItem() + $loop->index }}</td>
                                <td>{{ optional($bill->student)->number }}@if($bill->student?->isRegistration()) <span class="badge badge-warning">Form One</span>@endif</td>
                                <td>{{ optional($bill->student)->first_name }} {{ optional($bill->student)->last_name }}</td>
                                <td>{{ optional(optional($bill->student)->class)->name }}</td>
                                <td>{{ \App\Services\FeeAccount::label($bill) }}</td>
                                <td class="text-right">{{ number_format($bill->total_amount, 2) }}</td>
                                <td class="text-right">{{ number_format($bill->amount_paid, 2) }}</td>
                                <td class="text-right">{{ number_format($bill->balance, 2) }}</td>
                                <td>
                                    <span class="badge badge-{{ ['paid' => 'success', 'partial' => 'warning', 'overpaid' => 'info'][$bill->status] ?? 'secondary' }}">
                                        {{ $bill->status === 'overpaid' ? 'Credit' : ucfirst($bill->status) }}
                                    </span>
                                </td>
                                <td>{{ $bill->due_date ? $bill->due_date->format('d M Y') : '-' }}</td>
                                <td class="text-nowrap">
                                    <a href="{{ route('finance.student-bills.show', $bill) }}" class="btn btn-sm btn-info">
                                        <i class="fas fa-eye"></i> View
                                    </a>
                                    @can('edit student bills')
                                    <a href="{{ route('finance.student-bills.edit', $bill) }}" class="btn btn-sm btn-warning">
                                        <i class="fas fa-edit"></i> Edit
                                    </a>
                                    @endcan
                                    @can('delete student bills')
                                    <form action="{{ route('finance.student-bills.destroy', $bill) }}" method="POST" class="d-inline" onsubmit="return confirm('Delete this bill?')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-danger">
                                            <i class="fas fa-trash"></i> Delete
                                        </button>
                                    </form>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="text-center text-muted">No student bills found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-3">
                {{ $studentBills->links('pagination::bootstrap-4') }}
            </div>
        </div>
    </div>
</div>
@stop
