@extends('adminlte::page')

@section('title', 'Server check — Super Admin')

@section('content_header')
    <h1 class="m-0"><i class="fas fa-tachometer-alt mr-2"></i>Server check</h1>
@endsection

@section('content')
    <p class="text-muted mb-3">
        What decides how many people ShulePRO can serve at the same time, read from the running website.
        Nothing here changes anything. This page took {{ $pageMs }} ms to prepare.
    </p>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-sm mb-0">
                <tbody>
                    @foreach($checks as [$label, $value, $status, $advice])
                        <tr>
                            <td style="width: 34px" class="text-center align-middle">
                                @if($status === 'ok')
                                    <i class="fas fa-check-circle text-success" title="Good"></i>
                                @elseif($status === 'warn')
                                    <i class="fas fa-exclamation-triangle text-warning" title="Check"></i>
                                @else
                                    <i class="fas fa-times-circle text-danger" title="Fix"></i>
                                @endif
                            </td>
                            <td style="width: 28%" class="font-weight-bold">{{ $label }}</td>
                            <td>
                                {{ $value }}
                                @if($advice)
                                    <div class="small {{ $status === 'ok' ? 'text-muted' : '' }}">{{ $advice }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">This server</h3></div>
        <div class="card-body p-0">
            <table class="table table-sm mb-0">
                @foreach($server as $label => $value)
                    <tr><td style="width: 34px"></td><td style="width: 28%" class="font-weight-bold">{{ $label }}</td><td>{{ $value }}</td></tr>
                @endforeach
            </table>
        </div>
        <div class="card-footer small text-muted">
            On cPanel hosting the plan's limits matter as much as the code: cPanel → <strong>Resource Usage</strong> shows the
            processes (Entry Processes), processor and memory the account may use, and how often visitors were turned away
            because a limit was reached ("faults").
        </div>
    </div>
@endsection
