@extends('adminlte::page')

@section('title', 'Balances Brought Forward')

@section('content_header')
    <h1 class="m-0 text-dark"><i class="fas fa-balance-scale mr-2"></i> Balances Brought Forward</h1>
@stop

@section('content')
<div class="container-fluid">
    @if($report)
        <div class="alert {{ $report['saved'] ? 'alert-success' : 'alert-info' }}">
            <strong>{{ $report['saved'] ? 'Imported' : 'Checked, nothing saved' }}:</strong>
            {{ $report['students'] }} students, balances at the end of {{ $report['year'] }}.
            {{ $report['debts'] }} owe TZS {{ number_format($report['debt_total']) }};
            {{ $report['credits'] }} have credit of TZS {{ number_format($report['credit_total']) }};
            {{ $report['paid_up'] }} are paid up.
        </div>
        @if(! empty($report['guardians']))
            @php($g = $report['guardians'])
            <div class="alert alert-light border">
                <strong>Guardians (from the sheet's phone numbers):</strong>
                {{ $g['already'] }} students already linked to a guardian with one of their numbers;
                {{ $g['to_existing'] }} {{ $report['saved'] ? 'linked' : 'to link' }} to an existing guardian;
                {{ $g['to_new'] }} {{ $report['saved'] ? 'linked' : 'to link' }} to {{ $g['created'] }} new guardian(s), brothers and sisters on one number sharing one;
                {{ $g['no_phone'] }} with no number in the file, left as they are.
                New guardians are named "Mzazi wa &lt;student&gt;" until the parent registers on the school website.
                @if($g['moved'])
                    <div class="mt-2"><strong>{{ $report['saved'] ? 'Moved' : 'Will move' }} from a guardian with another number:</strong></div>
                    <ul class="mb-0">
                        @foreach($g['moved'] as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                @endif
                @if($g['kept'])
                    <div class="mt-2"><strong>Kept with their guardian (parent login, another number):</strong></div>
                    <ul class="mb-0">
                        @foreach($g['kept'] as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
        @if(! empty($report['other_bills']))
            <div class="alert alert-warning">
                <strong>Check these students:</strong> they already have other bills with a balance in ShulePRO.
                The year-end balance should already include last year's fees, so the same money could count twice.
                Close or adjust those bills, or leave the student out of the file.
                <ul class="mb-0">
                    @foreach($report['other_bills'] as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if($report['not_found'] || $report['bad_rows'])
            <div class="alert alert-warning">
                <strong>Rows not imported:</strong>
                <ul class="mb-0">
                    @foreach($report['not_found'] as $line)
                        <li>No student with this admission number: {{ $line }}</li>
                    @endforeach
                    @foreach($report['bad_rows'] as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif

    <div class="row">
        <div class="col-lg-7">
            <div class="card card-outline card-primary shadow-sm">
                <div class="card-header"><h3 class="card-title">Import the year-end balances</h3></div>
                <div class="card-body">
                    <p>Upload one row per student, with these column names in the first row:</p>
                    <ul>
                        <li><code>admission_no</code>: the ShulePRO admission number</li>
                        <li><code>balance</code>: positive if the student owes the school, negative for credit (paid in advance), 0 if paid up</li>
                        <li><code>account_code</code>: the student's code in the accounting system (optional)</li>
                        <li><code>phones</code>: parent phone numbers, separated by <code>/</code> (optional). Parents give one of these, the student's or the guardian's phone, to open the fees on the school website. The first number also links the student to a guardian: an existing guardian with one of these numbers, or a new one (brothers and sisters on one number share one guardian).</li>
                    </ul>
                    <p class="text-muted">Each student gets one "Balance brought forward" bill for the year. A credit is a negative bill, so it lowers the new year's balance without counting as money received. Importing again replaces the totals and never adds twice.</p>

                    <form action="{{ route('finance.balances.store') }}" method="POST" enctype="multipart/form-data">
                        @csrf
                        <div class="form-group">
                            <label for="file">File (CSV or Excel)</label>
                            <input type="file" name="file" id="file" class="form-control-file @error('file') is-invalid @enderror" accept=".csv,.xlsx,.xls" required>
                            @error('file') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                        </div>
                        <div class="form-group">
                            <label for="year">Balances at the end of</label>
                            <input type="number" name="year" id="year" class="form-control" style="max-width:140px" value="{{ old('year', $defaultYear) }}" required>
                        </div>
                        <div class="form-check mb-3">
                            <input type="checkbox" name="check_only" id="check_only" value="1" class="form-check-input" checked>
                            <label for="check_only" class="form-check-label">Check only (save nothing). Untick to import.</label>
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-upload mr-1"></i> Upload</button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card shadow-sm">
                <div class="card-header"><h3 class="card-title">Already imported</h3></div>
                <div class="card-body p-0">
                    <table class="table mb-0">
                        <thead><tr><th>Year</th><th>Students</th><th>Owed (TZS)</th><th>Credit (TZS)</th></tr></thead>
                        <tbody>
                            @forelse($years as $y)
                                <tr>
                                    <td>{{ $y->year }}</td>
                                    <td>{{ $y->students }}</td>
                                    <td>{{ number_format($y->debts) }}</td>
                                    <td>{{ number_format($y->credits) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">Nothing yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@stop
