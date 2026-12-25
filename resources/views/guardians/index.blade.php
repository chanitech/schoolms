@extends('adminlte::page')

@section('title', 'Guardians')

@section('content_header')
    <h1 class="mb-3"><i class="fas fa-user-shield"></i> Guardians</h1>
@stop

@section('content')
    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-check-circle"></i> {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @if(session('new_staff_credentials'))
        @php $creds = session('new_staff_credentials'); @endphp
        <div class="card card-outline card-warning mb-3">
            <div class="card-header">
                <h3 class="card-title"><i class="fas fa-key mr-1"></i> New Guardian Login Details</h3>
            </div>
            <div class="card-body">
                <p class="text-muted mb-2">
                    Share these with <strong>{{ $creds['name'] }}</strong> now — this won't be shown again.
                    Guardians log in with their phone number, not email; their default password is
                    @if(!empty($creds['password_note'])) <strong>{{ $creds['password_note'] }}</strong> @else the password shown below @endif,
                    and they should change it after logging in.
                </p>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm mb-0" style="max-width:420px">
                        <tr><th style="width:110px">School Code</th><td><code>{{ $creds['school_code'] ?? '—' }}</code></td></tr>
                        <tr><th>Phone</th><td><code>{{ $creds['phone'] ?? '—' }}</code></td></tr>
                        <tr><th>Password</th><td><code>{{ $creds['password'] }}</code></td></tr>
                    </table>
                </div>
            </div>
        </div>
    @endif

    <div class="card shadow">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title"><i class="fas fa-list"></i> Guardian Records</h3>
            <a href="{{ route('guardians.create') }}" class="btn btn-primary btn-sm">
                <i class="fas fa-plus"></i> Add Guardian
            </a>
        </div>

        <div class="card-body table-responsive">
            <form method="GET" action="{{ route('guardians.index') }}" class="mb-3" role="search">
                <div class="input-group">
                    <input type="search" name="search" value="{{ $search }}" class="form-control" maxlength="100"
                           placeholder="Search by name, phone, email, national ID, or a child's name or admission number" aria-label="Search guardians">
                    <div class="input-group-append">
                        <button class="btn btn-secondary" type="submit"><i class="fas fa-search"></i> Search</button>
                        @if($search !== '')
                            <a href="{{ route('guardians.index') }}" class="btn btn-outline-secondary">Clear</a>
                        @endif
                    </div>
                </div>
                @if($search !== '')
                    <div class="small text-muted mt-1">
                        {{ number_format($guardians->total()) }} {{ $guardians->total() === 1 ? 'guardian' : 'guardians' }} found for "{{ $search }}".
                    </div>
                @endif
            </form>

            <table class="table table-bordered table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Name</th>
                        <th>Gender</th>
                        <th>Relation</th>
                        <th>Phone</th>
                        <th>Email</th>
                        <th>Students</th>
                        <th width="150">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($guardians as $guardian)
                        <tr>
                            <td>
                                <a href="{{ route('guardians.show', $guardian->id) }}">
                                    {{ $guardian->first_name }} {{ $guardian->last_name }}
                                </a>
                            </td>
                            <td>{{ ucfirst($guardian->gender) }}</td>
                            <td>{{ $guardian->relation_to_student }}</td>
                            <td>{{ $guardian->phone }}</td>
                            <td>{{ $guardian->email ?? '-' }}</td>
                            <td>
                                <span class="badge bg-info">{{ $guardian->students->count() }}</span>
                            </td>
                            <td>
                                <a href="{{ route('guardians.edit', $guardian->id) }}" 
                                   class="btn btn-sm btn-warning">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form action="{{ route('guardians.destroy', $guardian->id) }}" 
                                      method="POST" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" 
                                            class="btn btn-sm btn-danger"
                                            onclick="return confirm('Are you sure you want to delete this guardian?')">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted">{{ $search !== '' ? 'No guardian matches "'.$search.'".' : 'No guardians found.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="card-footer">
            {{ $guardians->links() }}
        </div>
    </div>
@stop
