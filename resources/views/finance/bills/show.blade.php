@extends('adminlte::page')

@section('title', 'Class Bill Details')

@section('content_header')
    <h1>Class Bill Details</h1>
@stop

@section('content')
<div class="card">
    <div class="card-body">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        <h4>{{ $bill->title }}</h4>
        <p><strong>Description:</strong> {{ $bill->description }}</p>
        <p><strong>Academic year:</strong> {{ $bill->academicSession?->name ?? 'Not set' }}</p>
        <p><strong>Class:</strong> {{ $bill->schoolClass?->name ?? 'N/A' }}</p>
        <p><strong>Amount:</strong> {{ number_format($bill->amount, 2) }}</p>
        <p><strong>Students:</strong> {{ $bill->studentBills->count() }}</p>
        <p><strong>Due Date:</strong> {{ $bill->due_date?->format('Y-m-d') ?? '-' }}</p>

        @if($late->isNotEmpty())
            <div class="alert alert-warning">
                @if($bill->for_new_students)
                    <strong>{{ $late->count() }} Form One registrations of this year don't have this fee yet:</strong>
                @else
                    <strong>{{ $late->count() }} students of {{ $bill->schoolClass?->name }} joined after this bill was made and don't have it:</strong>
                @endif
                {{ $late->map(fn ($s) => $s->number.' '.$s->full_name)->implode(', ') }}.
                @can('create bills')
                    <form action="{{ route('finance.bills.add-students', $bill) }}" method="POST" class="mt-2"
                          onsubmit="return confirm(@js('Give this bill to these '.$late->count().' students?'))">
                        @csrf
                        <button class="btn btn-sm btn-primary">Give to new students</button>
                        <small class="text-muted ms-2">Any credit they have pays it at once.</small>
                    </form>
                @endcan
            </div>
        @endif

        <h5>Assigned Students</h5>
        <table class="table table-bordered">
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Amount</th>
                    <th>Paid Amount</th>
                    <th>Balance</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($bill->studentBills as $sb)
                    <tr>
                        <td>{{ $sb->student?->full_name ?? 'Removed student' }} <small class="text-muted">{{ $sb->student?->number }}</small></td>
                        <td>{{ number_format($sb->total_amount, 2) }}</td>
                        <td>{{ number_format($sb->amount_paid, 2) }}</td>
                        <td>{{ number_format($sb->balance, 2) }}</td>
                        <td>{{ $sb->status }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@stop
