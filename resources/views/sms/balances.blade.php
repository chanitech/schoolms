@extends('adminlte::page')

@section('title', 'Fee Balance SMS')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h1 class="m-0"><i class="fas fa-file-invoice-dollar mr-2"></i>Fee Balance SMS</h1>
        <a href="{{ route('sms.index', ['category' => 'balance']) }}" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-history mr-1"></i> Sent Messages
        </a>
    </div>
@stop

@section('content')
<div class="container-fluid">
    @include('partials.flash')
    @include('sms.partials.credit')
    @if($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    @unless($configured)
    <div class="alert alert-warning">
        <i class="fas fa-exclamation-circle mr-1"></i>
        The SMS gateway is not connected yet: <code>BEEM_API_KEY</code> and <code>BEEM_SECRET_KEY</code> are not set, so nothing will be sent.
    </div>
    @endunless

    <div class="row">
        <div class="col-lg-7">
            <div class="card card-outline card-primary">
                <div class="card-header"><h3 class="card-title">Who gets it</h3></div>
                <form method="GET" action="{{ route('sms.balances') }}">
                    <div class="card-body">
                        <p class="text-muted small">
                            Each parent gets one SMS with their child's whole fee balance: every bill, with the credit or debt brought forward
                            from last year. Only students who owe and whose guardian has a valid phone number are texted. Each SMS is paid for.
                        </p>
                        <div class="form-group">
                            <label for="class_id">Class</label>
                            <select name="class_id" id="class_id" class="form-control" required>
                                <option value="">Choose a class</option>
                                <option value="all" {{ $classId === 'all' ? 'selected' : '' }}>Every class</option>
                                @foreach($classes as $class)
                                    <option value="{{ $class->id }}" {{ (string) $classId === (string) $class->id ? 'selected' : '' }}>{{ $class->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group mb-0">
                            <label for="pay_info">How to pay <span class="text-muted font-weight-normal">(optional, added to each SMS)</span></label>
                            <input type="text" name="pay_info" id="pay_info" maxlength="60" class="form-control"
                                   value="{{ $payInfo }}" placeholder="e.g. Lipa NMB, NBC au CRDB. Maelezo: tovuti ya shule">
                            <small class="form-text text-muted">Up to 60 characters, so the SMS stays one message.</small>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button class="btn btn-outline-primary"><i class="fas fa-eye mr-1"></i>Check who gets it</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-lg-5">
            @if($summary)
                <div class="card card-outline card-success">
                    <div class="card-header"><h3 class="card-title">Ready to send</h3></div>
                    <div class="card-body">
                        <dl class="row mb-2">
                            <dt class="col-7">Active students</dt><dd class="col-5 text-right">{{ number_format($summary['students']) }}</dd>
                            <dt class="col-7">Parents to text</dt><dd class="col-5 text-right">{{ number_format($summary['recipients']) }}</dd>
                            <dt class="col-7 font-weight-normal text-muted">Not texted (paid up, credit or no phone)</dt><dd class="col-5 text-right text-muted">{{ number_format($summary['others']) }}</dd>
                            @if($summary['sent_today'])
                                <dt class="col-7 font-weight-normal text-muted">Already texted today (skipped)</dt><dd class="col-5 text-right text-muted">{{ number_format($summary['sent_today']) }}</dd>
                            @endif
                            <dt class="col-7">Their balances</dt><dd class="col-5 text-right">TZS {{ number_format($summary['total']) }}</dd>
                        </dl>
                        @foreach($summary['samples'] as $sample)
                            <div class="border rounded bg-light p-2 mb-2 small">{{ $sample }}</div>
                        @endforeach
                        @if($summary['recipients'])
                            <p class="small text-muted mb-0">
                                Longest message: {{ $summary['longest'] }} characters ({{ $summary['longest'] <= 160 ? 'one SMS each' : 'more than one SMS' }}).
                            </p>
                        @endif
                    </div>
                    @if($summary['recipients'] > $summary['sent_today'])
                        <div class="card-footer">
                            <form method="POST" action="{{ route('sms.balances.send') }}"
                                  onsubmit="return confirm(@js('Send the fee balance by SMS to '.($summary['recipients'] - $summary['sent_today']).' parent(s)?'))">
                                @csrf
                                <input type="hidden" name="class_id" value="{{ $classId }}">
                                <input type="hidden" name="pay_info" value="{{ $payInfo }}">
                                <button class="btn btn-success"><i class="fas fa-paper-plane mr-1"></i>Send to {{ number_format($summary['recipients'] - $summary['sent_today']) }} parent(s)</button>
                            </form>
                        </div>
                    @endif
                </div>
            @else
                <div class="card">
                    <div class="card-body text-muted small">
                        Choose a class and press <b>Check who gets it</b> to see how many parents will be texted and the message they get.
                        Messages are in {{ $settings['language'] === 'en' ? 'English' : 'Kiswahili' }} and signed
                        "{{ $settings['signature'] ?: $school->name }}" (SMS → Automatic SMS).
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
@stop
