@extends('adminlte::page')

@php
    $reg = (array) $student->registration;
    $val = fn ($key, $default = null) => old($key, data_get($reg, $key, $default));
@endphp

@section('title', 'Edit Form One registration')

@section('content_header')
    <h1><i class="fas fa-pen"></i> {{ $student->full_name }} <small class="text-muted">{{ $student->form_one_reference }}</small></h1>
@stop

@section('content')
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif

    <form method="POST" action="{{ route('form-one.registrations.update', $student->id) }}">
        @csrf @method('PUT')
        <div class="row">
            <div class="col-lg-6">
                <div class="card card-primary card-outline">
                    <div class="card-header"><h3 class="card-title">Student</h3></div>
                    <div class="card-body">
                        <div class="form-row">
                            <div class="form-group col-md-4"><label>First name</label><input name="first_name" class="form-control" value="{{ old('first_name', $student->first_name) }}" required maxlength="80"></div>
                            <div class="form-group col-md-4"><label>Middle name</label><input name="middle_name" class="form-control" value="{{ old('middle_name', $student->middle_name) }}" maxlength="80"></div>
                            <div class="form-group col-md-4"><label>Last name</label><input name="last_name" class="form-control" value="{{ old('last_name', $student->last_name) }}" required maxlength="80"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-4">
                                <label>Gender</label>
                                <select name="gender" class="form-control" required>
                                    <option value="male" @selected(old('gender', $student->gender) === 'male')>Male</option>
                                    <option value="female" @selected(old('gender', $student->gender) === 'female')>Female</option>
                                </select>
                            </div>
                            <div class="form-group col-md-4"><label>Date of birth</label><input type="date" name="date_of_birth" class="form-control" value="{{ old('date_of_birth', $student->date_of_birth ? \Carbon\Carbon::parse($student->date_of_birth)->format('Y-m-d') : '') }}" required></div>
                            <div class="form-group col-md-4"><label>Place of birth</label><input name="birth_region" class="form-control" value="{{ $val('birth_region') }}" maxlength="80"></div>
                        </div>
                        <div class="form-group"><label>Religion</label><input name="religion" class="form-control" value="{{ $val('religion') }}" maxlength="80"></div>
                        <div class="form-group mb-0"><label>Notes</label><textarea name="notes" rows="3" class="form-control" maxlength="2000">{{ $val('notes') }}</textarea></div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card card-outline card-secondary">
                    <div class="card-header"><h3 class="card-title">Custodian</h3></div>
                    <div class="card-body">
                        <div class="form-row">
                            <div class="form-group col-md-6"><label>Name</label><input name="custodian[name]" class="form-control" value="{{ $val('custodian.name') }}" required maxlength="150"></div>
                            <div class="form-group col-md-6"><label>Relationship</label><input name="custodian[relationship]" class="form-control" value="{{ $val('custodian.relationship') }}" maxlength="60"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-6">
                                <label>Phone</label>
                                <input class="form-control" value="{{ $reg['custodian']['phone'] ?? '' }}" disabled>
                                <small class="text-muted">Parents find the bill with this number on the website, so it is not changed here.</small>
                            </div>
                            <div class="form-group col-md-6"><label>Email</label><input type="email" name="custodian[email]" class="form-control" value="{{ $val('custodian.email') }}" maxlength="150"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-group col-md-6"><label>Region</label><input name="address[region]" class="form-control" value="{{ $val('address.region') }}" maxlength="80"></div>
                            <div class="form-group col-md-6"><label>District</label><input name="address[district]" class="form-control" value="{{ $val('address.district') }}" maxlength="80"></div>
                        </div>
                        <div class="form-row mb-0">
                            <div class="form-group col-md-8 mb-0"><label>Street / village</label><input name="address[street]" class="form-control" value="{{ $val('address.street') }}" maxlength="150"></div>
                            <div class="form-group col-md-4 mb-0"><label>P.O. Box</label><input name="address[po_box]" class="form-control" value="{{ $val('address.po_box') }}" maxlength="60"></div>
                        </div>
                    </div>
                </div>
                @foreach(['father' => 'Father', 'mother' => 'Mother'] as $key => $label)
                    <div class="card card-outline card-secondary">
                        <div class="card-header"><h3 class="card-title">{{ $label }}</h3></div>
                        <div class="card-body form-row">
                            <div class="form-group col-md-5 mb-0"><label>Name</label><input name="{{ $key }}[name]" class="form-control" value="{{ $val($key.'.name') }}" maxlength="150"></div>
                            <div class="form-group col-md-3 mb-0"><label>Phone</label><input name="{{ $key }}[phone]" class="form-control" value="{{ $val($key.'.phone') }}" maxlength="30"></div>
                            <div class="form-group col-md-4 mb-0"><label>Occupation</label><input name="{{ $key }}[occupation]" class="form-control" value="{{ $val($key.'.occupation') }}" maxlength="120"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        <button class="btn btn-primary"><i class="fas fa-save"></i> Save details</button>
        <a href="{{ route('form-one.registrations.show', $student->id) }}" class="btn btn-secondary">Cancel</a>
        <p class="text-muted small mt-2">The bill (fees, bus, shop, pocket money) is what the parent chose on the website; payments are verified on Verify/Flag Payments.</p>
    </form>
@stop
