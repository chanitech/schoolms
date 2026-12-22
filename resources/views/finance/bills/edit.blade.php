@extends('adminlte::page')

@section('title', 'Edit Class Bill')

@section('content_header')
    <h1>Edit Class Bill</h1>
@stop

@section('content')
<div class="card">
    <div class="card-body">
        <form action="{{ route('finance.bills.update', $bill->id) }}" method="POST">
            @csrf
            @method('PUT')

            <div class="form-group mb-3">
                <label for="title">Title</label>
                <input type="text" name="title" class="form-control" value="{{ old('title', $bill->title) }}" required>
            </div>

            <div class="form-group mb-3">
                <label for="description">Description</label>
                <textarea name="description" class="form-control">{{ old('description', $bill->description) }}</textarea>
            </div>

            <div class="form-group mb-3">
                <label for="amount">Amount</label>
                <input type="number" step="0.01" name="amount" class="form-control" value="{{ old('amount', $bill->amount) }}" required>
                @if($billed > 0)
                    <small class="form-text text-muted">A new amount or due date also changes the {{ $billed }} students' bills; what they paid is kept.</small>
                @endif
            </div>

            <div class="form-group mb-3">
                <label for="academic_session_id">Academic year</label>
                <select name="academic_session_id" id="academic_session_id" class="form-control" required>
                    <option value="">Select academic year</option>
                    @foreach($sessions as $session)
                        <option value="{{ $session->id }}" {{ (string) old('academic_session_id', $bill->academic_session_id) === (string) $session->id ? 'selected' : '' }}>
                            {{ $session->name }}{{ $session->is_current ? ' (current)' : '' }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="form-group mb-3">
                <label for="class_id">Class</label>
                @if($billed > 0)
                    <input type="hidden" name="class_id" value="{{ $bill->class_id }}">
                    <input type="text" class="form-control" value="{{ $bill->schoolClass?->name ?? 'N/A' }}" disabled>
                    <small class="form-text text-muted">Given to {{ $billed }} students of this class. To bill another class, create a new bill.</small>
                @else
                    <select name="class_id" class="form-control" required>
                        <option value="">-- Select Class --</option>
                        @foreach($classes as $class)
                            <option value="{{ $class->id }}" {{ old('class_id', $bill->class_id) == $class->id ? 'selected' : '' }}>{{ $class->name }}</option>
                        @endforeach
                    </select>
                @endif
            </div>

            <div class="form-group mb-3">
                <label for="due_date">Due Date</label>
                <input type="date" name="due_date" class="form-control" value="{{ old('due_date', $bill->due_date?->format('Y-m-d')) }}">
            </div>

@php($termValue = $bill->term)
            <div class="form-group mb-3">
                <label for="term">Term</label>
                <select name="term" id="term" class="form-control" style="max-width: 360px">
                    <option value="">Whole year (or as the title says)</option>
                    <option value="1" {{ old('term', $termValue) == '1' ? 'selected' : '' }}>First term</option>
                    <option value="2" {{ old('term', $termValue) == '2' ? 'selected' : '' }}>Second term</option>
                </select>
                <small class="form-text text-muted">Students are <strong>cleared to report</strong> (and Form One registrations admitted) once the year's first-term bills and any older debt are paid; second-term bills do not count. Left empty, a title such as "School Fees Term 2" sets it; a whole-year bill must be paid in full.
                For Form One fees, parents may pay the first term only and add the second term later.</small>
            </div>

            <button type="submit" class="btn btn-primary">Update Bill</button>
        </form>
    </div>
</div>
@stop
