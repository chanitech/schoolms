@extends('adminlte::page')

@section('title', 'Promotion')

@section('content_header')
<h1><i class="fas fa-level-up-alt"></i> Move students up for the new year</h1>
@stop

@section('content')
@php
    $report = session('promotion_report');
    $selectedSession = old('to_session_id', $nextSession?->id);
@endphp

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif
@if(session('error'))
    <div class="alert alert-danger">{{ session('error') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif

@if($report)
    @if($report['problems'])
        <div class="alert alert-danger">
            <strong>Nothing was changed:</strong>
            <ul class="mb-0">@foreach($report['problems'] as $problem)<li>{{ $problem }}</li>@endforeach</ul>
        </div>
    @else
        <div class="alert {{ $report['saved'] ? 'alert-success' : 'alert-info' }}">
            <strong>{{ $report['saved'] ? 'Done:' : 'Checked, nothing saved:' }}</strong>
            {{ $report['moved'] }} students {{ $report['saved'] ? 'moved' : 'would move' }} up to {{ $report['session'] }},
            {{ $report['graduated'] }} {{ $report['saved'] ? 'graduated' : 'would graduate' }}{{ count($report['kept']) ? ', '.count($report['kept']).' stay in their class' : '' }}.
            <table class="table table-sm table-bordered bg-white mt-2 mb-2">
                <thead><tr><th>Class</th><th>Goes to</th><th class="text-right">Students</th><th class="text-right">Staying</th></tr></thead>
                <tbody>
                    @foreach($report['classes'] as $row)
                        <tr><td>{{ $row['class'] }}</td><td>{{ $row['to'] }}</td><td class="text-right">{{ $row['students'] }}</td><td class="text-right">{{ $row['staying'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            @if($report['kept'])
                <div><strong>Staying in their class:</strong> {{ implode('; ', $report['kept']) }}</div>
            @endif
            @if($report['unknown_keep'])
                <div class="text-danger"><strong>Not found (check these admission numbers):</strong> {{ implode(', ', $report['unknown_keep']) }}</div>
            @endif
            @unless($report['saved'])
                <div class="mt-1">If this is right, untick "Check only" below and run it again.</div>
            @endunless
        </div>
    @endif
@endif

@if($last)
    <div class="card card-outline card-warning">
        <div class="card-body d-flex justify-content-between align-items-center flex-wrap">
            <div>
                <strong>Last move:</strong> up to {{ $last['session'] }} on {{ \Carbon\Carbon::parse($last['made_at'])->format('d M Y H:i') }}:
                {{ $last['report']['moved'] }} moved up, {{ $last['report']['graduated'] }} graduated.
            </div>
            <form method="POST" action="{{ route('promotion.undo') }}" onsubmit="return confirm('Put every student of this move back in the class they were in before?');">
                @csrf
                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-undo"></i> Undo this move</button>
            </form>
        </div>
    </div>
@endif

<div class="card card-primary card-outline">
    <div class="card-body">
        <ul class="mb-0">
            <li>Every student of a class moves to the class you choose below; the top class graduates (they leave the class lists, their records stay).</li>
            <li>Names, guardians, parent logins, bills, payments and credits stay with each student. Bills already made keep their class.</li>
            <li>Do it once the year's results are finished and every student is in ShulePRO. New Form One students are added after the move.</li>
            <li>Make next year's class bills <strong>after</strong> the move: a class bill goes to the students who are in that class when it is made, and any credit a student has is used for it.</li>
            <li>Students repeating a class: write their admission numbers below and they stay where they are.</li>
        </ul>
    </div>
</div>

<form method="POST" action="{{ route('promotion.run') }}">
    @csrf
    <div class="card">
        <div class="card-body">
            <div class="form-group" style="max-width: 420px">
                <label for="to_session_id">Move into the academic session</label>
                <select name="to_session_id" id="to_session_id" class="form-control" required>
                    <option value="">Choose…</option>
                    @foreach($sessions as $session)
                        <option value="{{ $session->id }}" @selected((string) $selectedSession === (string) $session->id)>
                            {{ $session->name }}{{ $session->is_current ? ' (current)' : '' }}
                        </option>
                    @endforeach
                </select>
                @unless($nextSession)
                    <small class="form-text text-muted">Make next year's session first under Academic → Sessions, for example "2027" from 2027-01-01 to 2027-12-31. Make it the current session in January.</small>
                @endunless
            </div>

            <table class="table table-sm table-bordered">
                <thead class="thead-light">
                    <tr><th>Class now</th><th class="text-right">Active students</th><th>Moves to</th></tr>
                </thead>
                <tbody>
                    @forelse($classes as $class)
                        @php $chosen = old('moves.'.$class->id, $defaults[$class->id]); @endphp
                        <tr>
                            <td>{{ $class->name }}</td>
                            <td class="text-right">{{ $class->active_count }}</td>
                            <td>
                                <select name="moves[{{ $class->id }}]" class="form-control form-control-sm">
                                    @foreach($classes as $target)
                                        @continue($target->id === $class->id)
                                        <option value="{{ $target->id }}" @selected((string) $chosen === (string) $target->id)>{{ $target->name }}</option>
                                    @endforeach
                                    <option value="graduate" @selected($chosen === 'graduate')>Graduate (leaves school)</option>
                                    <option value="stay" @selected($chosen === 'stay')>Stay in {{ $class->name }}</option>
                                </select>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-muted">No classes yet.</td></tr>
                    @endforelse
                </tbody>
            </table>

            <div class="form-group">
                <label for="keep">Students repeating their class (admission numbers, optional)</label>
                <textarea name="keep" id="keep" rows="2" class="form-control" placeholder="e.g. 0164, 0201">{{ old('keep') }}</textarea>
            </div>

            <div class="form-check mb-3">
                <input type="hidden" name="check_only" value="0">
                <input type="checkbox" name="check_only" value="1" id="check_only" class="form-check-input" @checked(old('check_only', '1') === '1')>
                <label for="check_only" class="form-check-label"><strong>Check only</strong>: show what would happen, change nothing</label>
            </div>

            <button type="submit" class="btn btn-primary"><i class="fas fa-level-up-alt"></i> Move students up</button>
        </div>
    </div>
</form>
@stop
