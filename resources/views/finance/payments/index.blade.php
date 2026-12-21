@extends('adminlte::page')

@section('title', 'Payments')

@section('content_header')
    <h1 class="mb-3"><i class="fas fa-money-bill-wave"></i> Payments</h1>
@stop

@section('content')
<div class="card">
    <div class="card-body">

        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
            @can('record payments')
                <a href="{{ route('finance.payments.create') }}" class="btn btn-primary mb-2">
                    <i class="fas fa-plus"></i> Record Payment
                </a>
            @endcan
            @if($myBank)
                <span class="badge badge-info p-2 mb-2">{{ $banks[$myBank] }} payments only</span>
            @else
                <form method="GET" class="form-inline mb-2">
                    <select name="bank" class="form-control form-control-sm mr-2">
                        <option value="">All banks</option>
                        @foreach($banks as $code => $bankName)
                            <option value="{{ $code }}" {{ request('bank') === $code ? 'selected' : '' }}>{{ $bankName }}</option>
                        @endforeach
                        <option value="none" {{ request('bank') === 'none' ? 'selected' : '' }}>No bank</option>
                    </select>
                    <button class="btn btn-sm btn-secondary">Filter</button>
                </form>
            @endif
        </div>

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Student</th>
                    <th>Bill</th>
                    <th>Amount Paid</th>
                    <th>Bank</th>
                    <th>Payment Method</th>
                    <th>Date</th>
                    <th>Recorded By</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($payments as $payment)
                    <tr>
                        <td>{{ $loop->iteration + ($payments->currentPage() - 1) * $payments->perPage() }}</td>
                        <td>{{ $payment->studentBill->student->full_name ?? $payment->student->full_name ?? 'N/A' }}</td>
                        <td>
                            @if($payment->source === \App\Services\FeeAccount::SOURCE_WEBSITE && ! $payment->applied)
                                <span class="badge badge-info">Website</span>
                                {{ $payment->status === 'flagged' ? 'Not accepted' : 'Awaiting verification' }}
                            @else
                                {{ $payment->studentBill->bill->title ?? $payment->studentBill->notes ?? 'N/A' }}
                            @endif
                        </td>
                        <td>{{ number_format($payment->amount, 2) }}</td>
                        <td>{{ \App\Support\FeeBanks::name($payment->bank) ?? '-' }}</td>
                        <td>{{ $payment->payment_method ?? '-' }}</td>
                        <td>{{ $payment->payment_date->format('d M Y') }}</td>
                        <td>{{ $payment->user->name ?? ($payment->source === \App\Services\FeeAccount::SOURCE_WEBSITE ? 'Parent (website)' : 'N/A') }}</td>
                        <td>
                            <a href="{{ route('finance.payments.receipt', $payment->id) }}" class="btn btn-info btn-sm">
                                <i class="fas fa-receipt"></i> View
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="text-center">No payments recorded yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <div class="mt-3">
            {{ $payments->links() }}
        </div>

    </div>
</div>
@stop
