@extends('adminlte::page')

@section('title', 'Edit Staff')

@section('content_header')
    <h1 class="text-center text-success">Edit Staff Member</h1>
@stop

@section('content')
<div class="container-fluid">
    <div class="card card-outline card-success">
        <div class="card-header">
            <h3 class="card-title">Staff Information</h3>
            <div class="card-tools">
                <button type="button" class="btn btn-tool" data-card-widget="collapse">
                    <i class="fas fa-minus"></i>
                </button>
            </div>
        </div>
        <div class="card-body">
            <form action="{{ route('staff.update', $staff->id) }}" method="POST" enctype="multipart/form-data">
                @csrf
                @method('PUT')

                <div class="row">

                    <!-- First Name -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>First Name <span class="text-danger">*</span></label>
                            <input type="text" name="first_name" class="form-control @error('first_name') is-invalid @enderror"
                                   value="{{ old('first_name', $staff->first_name) }}" required>
                            @error('first_name')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <!-- Last Name -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Last Name <span class="text-danger">*</span></label>
                            <input type="text" name="last_name" class="form-control @error('last_name') is-invalid @enderror"
                                   value="{{ old('last_name', $staff->last_name) }}" required>
                            @error('last_name')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <!-- Email -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Email <small class="text-muted">(optional)</small></label>
                            <input type="email" name="email" class="form-control @error('email') is-invalid @enderror"
                                   value="{{ old('email', $emailValue) }}">
                            <small class="form-text text-muted">Leave blank for staff who have no email. They sign in with their phone number and password instead.</small>
                            @error('email')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <!-- Phone -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Phone</label>
                            <input type="text" name="phone" class="form-control @error('phone') is-invalid @enderror"
                                   value="{{ old('phone', $staff->phone) }}">
                            @error('phone')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <!-- Department -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Department <span class="text-danger">*</span></label>
                            <select name="department_id" class="form-control @error('department_id') is-invalid @enderror" required>
                                <option value="">-- Select Department --</option>
                                @foreach($departments as $dept)
                                    <option value="{{ $dept->id }}"
                                        {{ old('department_id', $staff->department_id) == $dept->id ? 'selected' : '' }}>
                                        {{ $dept->name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('department_id')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <!-- Position -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Position</label>
                            <input type="text" name="position" class="form-control @error('position') is-invalid @enderror"
                                   value="{{ old('position', $staff->position) }}">
                            @error('position')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <!-- Basic Salary -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Basic Salary (TZS) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <div class="input-group-prepend">
                                    <span class="input-group-text">TZS</span>
                                </div>
                                <input type="number" step="0.01" name="basic_salary"
                                       class="form-control @error('basic_salary') is-invalid @enderror"
                                       value="{{ old('basic_salary', $staff->basic_salary) }}" required>
                            </div>
                            @error('basic_salary')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @else
                                <small class="form-text text-muted">Monthly basic salary used for loan eligibility.</small>
                            @enderror
                        </div>
                    </div>

                    <!-- Hire Date -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Hire Date <span class="text-danger">*</span></label>
                            <input type="date" name="hire_date"
                                   class="form-control @error('hire_date') is-invalid @enderror"
                                   value="{{ old('hire_date', $staff->hire_date ? $staff->hire_date->format('Y-m-d') : '') }}" required>
                            @error('hire_date')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @else
                                <small class="form-text text-muted">Used to calculate years employed for loan eligibility.</small>
                            @enderror
                        </div>
                    </div>

                    <!-- Roles (Multiple) - FIXED to use $userRoles from controller -->
                    <div class="col-md-12">
                        <div class="form-group">
                            <label>Roles</label>
                            @unless($staff->user)
                                <div class="alert alert-warning py-2 small">This staff member has no login account, so roles cannot be saved and SMS sent to a role (SMS → Automatic SMS) do not reach them. Add them as staff with an email to give them an account, or list their phone under "Other people to tell".</div>
                            @endunless
                            <div class="row">
                                @foreach($roles as $role)
                                    <div class="col-md-3">
                                        <div class="form-check">
                                            <input type="checkbox" name="roles[]" value="{{ $role->name }}"
                                                   class="form-check-input" id="role-{{ $role->id }}"
                                                   {{ in_array($role->name, old('roles', $userRoles ?? [])) ? 'checked' : '' }}>
                                            <label class="form-check-label" for="role-{{ $role->id }}">{{ $role->name }}</label>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <!-- Fees bank (accountants) -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="fee_bank">Fees bank (accountants)</label>
                            <select name="fee_bank" id="fee_bank" class="form-control @error('fee_bank') is-invalid @enderror">
                                <option value="">None: not a bank's accountant</option>
                                @foreach($banks as $code => $bankName)
                                    <option value="{{ $code }}" {{ (string) old('fee_bank', $staff->user?->fee_bank) === (string) $code ? 'selected' : '' }}>{{ $bankName }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">An accountant with a bank sees, verifies and flags only the payments made through that bank. Leave it empty for the treasurer and chief accountant, who see every bank.</small>
                            @error('fee_bank') <span class="invalid-feedback d-block">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <!-- Photo -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Photo</label>
                            <input type="file" name="photo" class="form-control-file @error('photo') is-invalid @enderror">
                            @error('photo')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                            @if($staff->photo)
                                <div class="mt-2">
                                    <img src="{{ asset('storage/' . $staff->photo) }}" class="img-thumbnail" width="100">
                                </div>
                            @endif
                        </div>
                    </div>

                    <!-- Biometric ID -->
                    <div class="col-md-6">
                        <div class="form-group">
                            <label>Biometric ID</label>
                            <input type="text" name="biometric_id" class="form-control @error('biometric_id') is-invalid @enderror"
                                   value="{{ old('biometric_id', $staff->biometric_id) }}">
                            <small class="form-text text-muted">The ID assigned when this staff member's fingerprint was enrolled on the attendance device (e.g. ZKTeco K40). Leave blank if not enrolled.</small>
                            @error('biometric_id')
                                <span class="invalid-feedback">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    @if($staff->user)
                        <!-- Reset login password (optional) -->
                        <div class="col-md-12 mt-2">
                            <div class="card card-outline card-warning">
                                <div class="card-header py-2">
                                    <h3 class="card-title"><i class="fas fa-key mr-1"></i> Reset login password</h3>
                                </div>
                                <div class="card-body">
                                    <p class="text-muted small mb-3">
                                        Leave both boxes blank to keep the current password. Type a new one only to reset it —
                                        for example when {{ $staff->user->name }} is locked out. The new password works at once;
                                        tell them so they can sign in, and they can change it themselves afterwards.
                                    </p>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label>New password</label>
                                                <input type="text" name="password" autocomplete="new-password"
                                                       class="form-control @error('password') is-invalid @enderror"
                                                       placeholder="At least 8 characters">
                                                @error('password')
                                                    <span class="invalid-feedback">{{ $message }}</span>
                                                @enderror
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-group">
                                                <label>Repeat new password</label>
                                                <input type="text" name="password_confirmation" autocomplete="new-password"
                                                       class="form-control">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif

                    <!-- Submit Buttons -->
                    <div class="col-md-12 mt-3">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save"></i> Update Staff
                        </button>
                        <a href="{{ route('staff.index') }}" class="btn btn-secondary">
                            <i class="fas fa-times"></i> Cancel
                        </a>
                    </div>

                </div>
            </form>
        </div>
    </div>
</div>
@stop