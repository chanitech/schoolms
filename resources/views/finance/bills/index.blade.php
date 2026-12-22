@extends('adminlte::page')

@section('title', 'Class Bills')

@section('content_header')
    <h1>Class Bills</h1>
@stop

@section('content')
<div class="card">
    <div class="card-header">
        @can('create bills')
        <a href="{{ route('finance.bills.create') }}" class="btn btn-primary">Create Bill</a>
        @endcan
    </div>
    <div class="card-body">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        <form method="GET" class="row g-2 mb-3">
            <div class="col-md-4">
                <select name="academic_session_id" class="form-control">
                    <option value="">All academic years</option>
                    @foreach($sessions as $session)
                        <option value="{{ $session->id }}" {{ (string) request('academic_session_id') === (string) $session->id ? 'selected' : '' }}>{{ $session->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <select name="class_id" class="form-control">
                    <option value="">All classes</option>
                    @foreach($classes as $class)
                        <option value="{{ $class->id }}" {{ (string) request('class_id') === (string) $class->id ? 'selected' : '' }}>{{ $class->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <button class="btn btn-secondary">Filter</button>
            </div>
        </form>

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Academic year</th>
                    <th>Class</th>
                    <th>Amount</th>
                    <th>Students</th>
                    <th>Due Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($bills as $bill)
                    <tr>
                        <td>
                            {{ $bill->title }}
                            @if($bill->for_new_students)
                                <br><span class="badge badge-warning" title="Goes to the year's Form One registrations">New Form One{{ $bill->term ? ' · term '.$bill->term : '' }}</span>
                            @endif
                        </td>
                        <td>{!! $bill->academicSession ? e($bill->academicSession->name) : '<span class="text-danger">Not set: edit the bill</span>' !!}</td>
                        <td>{{ $bill->schoolClass?->name ?? 'N/A' }}</td>
                        <td>{{ number_format($bill->amount, 2) }}</td>
                        <td>
                            {{ $bill->student_bills_count }}
                            @if(($late[$bill->id] ?? 0) > 0)
                                <a href="{{ route('finance.bills.show', $bill->id) }}" class="badge bg-warning text-dark">{{ $late[$bill->id] }} new not billed</a>
                            @endif
                        </td>
                        <td>{{ $bill->due_date?->format('Y-m-d') ?? '-' }}</td>
                        <td>
                            <a href="{{ route('finance.bills.show', $bill->id) }}" class="btn btn-sm btn-info">View</a>
                            @can('edit bills')
                            <a href="{{ route('finance.bills.edit', $bill->id) }}" class="btn btn-sm btn-warning">Edit</a>
                            @endcan
                            @can('delete bills')
                            <form action="{{ route('finance.bills.destroy', $bill->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Delete this bill?')">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-danger">Delete</button>
                            </form>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted">No bills.</td></tr>
                @endforelse
            </tbody>
        </table>

        {{ $bills->links() }}
    </div>
</div>
@stop
