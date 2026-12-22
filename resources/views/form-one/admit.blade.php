@extends('adminlte::page')

@section('title', 'Admit '.$student->full_name)

@section('content_header')
    <h1><i class="fas fa-user-check"></i> Admit {{ $student->full_name }}</h1>
@stop

@section('content')
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <div class="row">
        <div class="col-lg-6">
            <div class="card card-success card-outline">
                <div class="card-body">
                    <p>
                        Admit the student when they report. They get their class and admission number and join the class lists,
                        attendance and results. The bills and payments from the registration stay on their account.
                    </p>
                    <p class="mb-3">
                        Bill: TZS {{ number_format($summary['totals']['billed']) }} ·
                        @if($summary['totals']['billed'] > 0 && $summary['totals']['balance'] <= 0)
                            <span class="badge badge-success">Paid in full</span>
                        @else
                            balance <strong>TZS {{ number_format($summary['totals']['balance']) }}</strong>
                        @endif
                    </p>

                    <form method="POST" action="{{ route('form-one.registrations.admit.store', $student->id) }}">
                        @csrf
                        <div class="form-group">
                            <label for="class_id">Class</label>
                            <select name="class_id" id="class_id" class="form-control" required>
                                <option value="">Select class</option>
                                @foreach($classes as $class)
                                    <option value="{{ $class->id }}" @selected((string) old('class_id', $formOneClassId) === (string) $class->id)>{{ $class->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="admission_no">Admission number</label>
                            <input type="text" name="admission_no" id="admission_no" class="form-control" value="{{ old('admission_no', $suggested) }}" required maxlength="50">
                            @if($suggested)
                                <small class="text-muted">Suggested: the next number in the school's series ({{ $suggested }}). Change it if the office gives another.</small>
                            @endif
                        </div>
                        @unless($student->date_of_birth)
                            <div class="form-group">
                                <label for="date_of_birth">Date of birth</label>
                                <input type="date" name="date_of_birth" id="date_of_birth" class="form-control @error('date_of_birth') is-invalid @enderror" value="{{ old('date_of_birth') }}" required>
                                <small class="text-muted">The parent's form did not give it (the website's first bills did not ask).</small>
                                @error('date_of_birth')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        @endunless
                        <div class="form-group">
                            <label for="admission_date">Admission date</label>
                            <input type="date" name="admission_date" id="admission_date" class="form-control" value="{{ old('admission_date', now()->toDateString()) }}" required>
                        </div>
                        <button class="btn btn-success"><i class="fas fa-user-check"></i> Admit</button>
                        <a href="{{ route('form-one.registrations.show', $student->id) }}" class="btn btn-secondary">Cancel</a>
                    </form>
                </div>
            </div>
        </div>
    </div>
@stop
