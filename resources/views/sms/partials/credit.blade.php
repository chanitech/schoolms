{{-- SMS credit summary at the top of every SMS page (App\Services\SmsCredit). --}}
@php
    $credit = \App\Services\SmsCredit::summary(request()->boolean('refresh_credit'));
    $bal = $credit['balance'];
    $checked = \Illuminate\Support\Carbon::parse($bal['checked_at'])->format('H:i');
@endphp
<div class="row sms-credit">
    <div class="col-lg-3 col-sm-6">
        <div class="info-box shadow-sm mb-3">
            <span class="info-box-icon {{ ! $bal['ok'] ? 'bg-danger' : ($credit['low'] ? 'bg-warning' : 'bg-success') }}"><i class="fas fa-coins"></i></span>
            <div class="info-box-content">
                <span class="info-box-text">SMS credit left</span>
                <span class="info-box-number" style="font-size: 1.4rem">{{ $bal['ok'] ? number_format($bal['balance']) : '—' }}</span>
                <span class="small text-muted">
                    Beem account · checked {{ $checked }} ·
                    <a href="{{ request()->fullUrlWithQuery(['refresh_credit' => 1]) }}">Check now</a>
                </span>
            </div>
        </div>
    </div>
    <div class="col-lg-3 col-sm-6">
        <div class="info-box shadow-sm mb-3">
            <span class="info-box-icon bg-info"><i class="fas fa-calendar-alt"></i></span>
            <div class="info-box-content">
                <span class="info-box-text">Used this month</span>
                <span class="info-box-number" style="font-size: 1.4rem">{{ number_format($credit['month']['credits']) }} <small>SMS</small></span>
                <span class="small text-muted">{{ number_format($credit['month']['messages']) }} {{ \Illuminate\Support\Str::plural('message', $credit['month']['messages']) }} since {{ now()->startOfMonth()->format('j M') }}</span>
            </div>
        </div>
    </div>
    <div class="col-lg-3 col-sm-6">
        <div class="info-box shadow-sm mb-3">
            <span class="info-box-icon bg-primary"><i class="fas fa-paper-plane"></i></span>
            <div class="info-box-content">
                <span class="info-box-text">Used today</span>
                <span class="info-box-number" style="font-size: 1.4rem">{{ number_format($credit['today']['credits']) }} <small>SMS</small></span>
                <span class="small text-muted">{{ number_format($credit['today']['messages']) }} {{ \Illuminate\Support\Str::plural('message', $credit['today']['messages']) }}</span>
            </div>
        </div>
    </div>
    <div class="col-lg-3 col-sm-6">
        <a href="{{ route('sms.index', ['status' => 'failed']) }}" class="text-reset">
            <div class="info-box shadow-sm mb-3">
                <span class="info-box-icon {{ $credit['failed'] ? 'bg-danger' : 'bg-secondary' }}"><i class="fas fa-exclamation-triangle"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Failed this month</span>
                    <span class="info-box-number" style="font-size: 1.4rem">{{ number_format($credit['failed']) }}</span>
                    <span class="small text-muted">{{ $credit['failed'] ? 'See why' : 'None' }}</span>
                </div>
            </div>
        </a>
    </div>
</div>

@if(! $bal['ok'])
    <div class="alert alert-danger py-2"><i class="fas fa-exclamation-circle mr-1"></i> The SMS credit could not be read: {{ $bal['error'] }}</div>
@elseif($credit['low'])
    <div class="alert alert-warning py-2">
        <i class="fas fa-exclamation-triangle mr-1"></i>
        The SMS credit is running low{{ $credit['daysLeft'] !== null ? ': about ' . $credit['daysLeft'] . ' ' . \Illuminate\Support\Str::plural('day', $credit['daysLeft']) . ' left at the recent pace' : '' }}.
        Buy more credit on <strong>engage.beem.africa</strong> before messages stop going out.
    </div>
@elseif($credit['daysLeft'] !== null)
    <p class="small text-muted mb-3">
        At the last 30 days' pace ({{ number_format($credit['recent']['credits']) }} SMS on this Beem account) the credit lasts about {{ number_format($credit['daysLeft']) }} {{ \Illuminate\Support\Str::plural('day', $credit['daysLeft']) }}.
    </p>
@endif
