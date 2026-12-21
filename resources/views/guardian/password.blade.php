@extends('adminlte::page')

@section('title', 'Change Password')

@section('content_header')
    <h1 class="m-0 text-dark"><i class="fas fa-key mr-2"></i> Change Password</h1>
@stop

@section('content')
<div class="container-fluid">
    <div class="row">
        <div class="col-lg-6 col-md-8">
            @if($mustChange)
                <div class="alert alert-info">
                    <i class="fas fa-info-circle mr-1"></i>
                    You signed in with your first password, your phone number. Please choose your own password to continue.
                </div>
            @endif

            <div class="card card-outline card-primary shadow-sm">
                <div class="card-body">
                    <form method="POST" action="{{ route('guardian.password.update') }}">
                        @csrf
                        @method('PUT')

                        @unless($mustChange)
                            <div class="form-group">
                                <label for="current_password">Current password</label>
                                <input type="password" name="current_password" id="current_password" autocomplete="current-password"
                                       class="form-control @error('current_password') is-invalid @enderror" required>
                                @error('current_password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                        @endunless

                        <div class="form-group">
                            <label for="password">New password</label>
                            <input type="password" name="password" id="password" autocomplete="new-password" minlength="6"
                                   class="form-control @error('password') is-invalid @enderror" required>
                            @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            <small class="text-muted">At least 6 characters, and not your phone number.</small>
                        </div>

                        <div class="form-group">
                            <label for="password_confirmation">New password again</label>
                            <input type="password" name="password_confirmation" id="password_confirmation" autocomplete="new-password" minlength="6"
                                   class="form-control" required>
                        </div>

                        <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i> Save password</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@stop
