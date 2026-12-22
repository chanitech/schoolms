@extends('adminlte::page')

@section('title', 'Cleared to report')

@section('content_header')
    <h1><i class="fas fa-user-check"></i> Cleared to report {{ $year }}</h1>
@stop

@section('content')
    @include('partials.flash')

    @if (! $year)
        <div class="alert alert-warning">There is no academic year yet. Create one under Academic Sessions (for example "2027").</div>
    @else
        <div class="callout callout-info">
            A student is <strong>cleared to report</strong> for {{ $year }} once the first-term fees of {{ $year }} and any debt from earlier years are paid, as verified by the accountants (a credit from earlier years counts).
            The bus, the shop, pocket money and second-term bills do not count.
            A Form One registration that is cleared is <strong>admitted at once</strong>: the next admission number, the Form One class with the fewest students, and the SMS chosen under SMS → Automatic SMS.
            It is checked every time a payment is verified or a bill changes, and every morning.
            @if ($registrations)
                <br><a href="{{ route('form-one.registrations.index') }}">{{ $registrations }} Form One {{ $registrations === 1 ? 'registration is' : 'registrations are' }} not admitted yet</a>.
            @endif
        </div>

        <div class="row">
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title mb-0">By class</h3>
                        @can('edit students')
                            <form method="POST" action="{{ route('clearance.check') }}" class="ml-auto">
                                @csrf
                                <button class="btn btn-sm btn-outline-primary"><i class="fas fa-sync-alt"></i> Check now</button>
                            </form>
                        @endcan
                    </div>
                    <div class="card-body p-0">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Class</th><th class="text-right">Students</th><th class="text-right">Cleared</th><th class="text-right">Not yet</th><th class="text-right">No {{ $year }} first-term bill</th></tr></thead>
                            <tbody>
                                @forelse ($summary as $id => $s)
                                    <tr>
                                        <td><a href="{{ route('clearance.index', ['class_id' => $id]) }}">{{ $s['class']->name ?? 'No class' }}</a></td>
                                        <td class="text-right">{{ $s['students'] }}</td>
                                        <td class="text-right text-success font-weight-bold">{{ $s['cleared'] }}</td>
                                        <td class="text-right">{{ $s['students'] - $s['cleared'] - $s['no_fees'] }}</td>
                                        <td class="text-right {{ $s['no_fees'] ? 'text-warning' : 'text-muted' }}">{{ $s['no_fees'] }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted">No students.</td></tr>
                                @endforelse
                            </tbody>
                            @if ($summary->count() > 1)
                                <tfoot><tr class="font-weight-bold">
                                    <td>All</td>
                                    <td class="text-right">{{ $summary->sum('students') }}</td>
                                    <td class="text-right text-success">{{ $summary->sum('cleared') }}</td>
                                    <td class="text-right">{{ $summary->sum('students') - $summary->sum('cleared') - $summary->sum('no_fees') }}</td>
                                    <td class="text-right">{{ $summary->sum('no_fees') }}</td>
                                </tr></tfoot>
                            @endif
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h3 class="card-title">What counts: {{ $year }} class bills</h3></div>
                    <div class="card-body p-0">
                        <table class="table table-sm small mb-0">
                            @forelse ($bills as $b)
                                <tr>
                                    <td class="text-nowrap">{{ $b['bill']->schoolClass->name ?? '' }}</td>
                                    <td>{{ $b['bill']->title }}</td>
                                    <td class="text-nowrap">
                                        @if ((int) $b['term'] === 2)
                                            <span class="badge badge-secondary">Second term: not counted</span>
                                        @elseif ((int) $b['term'] === 1)
                                            <span class="badge badge-success">First term</span>
                                        @else
                                            <span class="badge badge-warning" title="No term set: the whole bill must be paid. Set the term on the bill if it covers the whole year.">Whole year: all of it</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td class="text-muted">No class bills of {{ $year }} yet. Students are cleared once they exist and are paid: create them under Fees &amp; Payments → Class Bills, choosing the term.</td></tr>
                            @endforelse
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <form method="GET" class="form-inline">
                    <select name="class_id" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
                        <option value="">All classes</option>
                        @foreach ($classes as $class)
                            <option value="{{ $class->id }}" @selected($classId === $class->id)>{{ $class->name }}</option>
                        @endforeach
                    </select>
                    <select name="show" class="form-control form-control-sm mr-2" onchange="this.form.submit()">
                        <option value="">Everyone</option>
                        <option value="cleared" @selected($show === 'cleared')>Cleared</option>
                        <option value="not_cleared" @selected($show === 'not_cleared')>Not cleared yet</option>
                        <option value="no_fees" @selected($show === 'no_fees')>No first-term bill</option>
                    </select>
                    <span class="text-muted small">{{ $list->count() }} {{ $list->count() === 1 ? 'student' : 'students' }}</span>
                </form>
            </div>
            <div class="card-body p-0 table-responsive">
                <table class="table table-sm table-striped mb-0">
                    <thead><tr><th>Adm. no.</th><th>Student</th><th>Class</th><th class="text-right">Older debt</th><th class="text-right">First term {{ $year }}</th><th class="text-right">Still to pay</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($list->take(500) as $row)
                            @php($s = $row['student'])
                            @php($st = $row['status'])
                            <tr>
                                <td>{{ $s->admission_no }}</td>
                                <td><a href="{{ route('students.show', $s->id) }}">{{ trim($s->first_name.' '.$s->last_name) }}</a></td>
                                <td>{{ $s->class->name ?? '' }}</td>
                                <td class="text-right">{{ $st['debt'] ? number_format($st['debt']) : '' }}</td>
                                <td class="text-right">{{ $st['has_fees'] ? number_format($st['first_term']) : '' }}</td>
                                <td class="text-right">{{ $st['has_fees'] && $st['remaining'] > 0 ? number_format($st['remaining']) : '' }}</td>
                                <td>
                                    @if ($st['cleared'])
                                        <span class="badge badge-success">Cleared</span>
                                        @if ($s->cleared_at && (int) $s->cleared_for_year === $year)<small class="text-muted">{{ $s->cleared_at->format('d M') }}</small>@endif
                                    @elseif (! $st['has_fees'])
                                        <span class="badge badge-light">No first-term bill</span>
                                    @else
                                        <span class="badge badge-warning">Not yet</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-muted">No students.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if ($list->count() > 500)
                    <p class="small text-muted p-2 mb-0">The first 500 are shown: choose a class to see the rest.</p>
                @endif
            </div>
        </div>
    @endif
@stop
