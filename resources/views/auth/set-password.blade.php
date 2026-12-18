<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Choose your password</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family:"Segoe UI", "Helvetica Neue", Helvetica, Arial, sans-serif;
    min-height: 100vh;
    background: #1b2956;
    display: flex; align-items: center; justify-content: center;
    padding: 1rem;
}

.card {
    background: #fff;
    border-radius: .5rem;
    width: 100%; max-width: 420px;
    box-shadow:0 0 1px rgba(0,0,0,.125), 0 1px 3px rgba(0,0,0,.2);
    overflow: hidden;
}

.card-top {
    background:#1b2956;
    padding: 2rem 2rem 1.6rem;
    text-align: center; color: #fff;
}
.school-logo { height: 56px; width: auto; margin: 0 auto .8rem; display: block; }
.card-top h2 { font-size: 1.2rem; font-weight:700; }
.card-top p  { font-size: .82rem; opacity: .8; margin-top: .3rem; }

.card-body { padding: 1.8rem 2rem 2rem; }

.intro { font-size: .86rem; color: #475569; line-height: 1.5; margin-bottom: 1.2rem; }

fieldset { border: none; margin-bottom: .4rem; }
legend {
    font-size: .78rem; font-weight: 700; color: #1b2956;
    text-transform: uppercase; letter-spacing: .03em; margin-bottom: .7rem;
}

.form-group { margin-bottom: 1.1rem; }
label { display: block; font-size: .8rem; font-weight: 700; color: #334155; margin-bottom: .4rem; }

input[type="text"], input[type="date"], input[type="password"] {
    width: 100%; padding: .72rem .9rem;
    border: 1.8px solid #e2e8f0; border-radius:.25rem;
    font-size: .95rem; color: #1e293b; outline: none; background: #fff;
}
input:focus { border-color: #fbb516; box-shadow: 0 0 0 3px rgba(201,162,75,.18); }
input.is-invalid { border-color: #ef4444; }

.error-msg {
    background: #fef2f2; border: 1px solid #fecaca;
    border-radius:.25rem; padding: .6rem .9rem;
    color: #dc2626; font-size: .8rem; margin-bottom: 1rem;
}

.hint { font-size: .73rem; color: #94a3b8; margin-top: .3rem; }

.btn-primary {
    width: 100%; padding: .85rem;
    background:#1b2956; color: #fff; border: none; border-radius:.25rem;
    font-size: 1rem; font-weight: 700; cursor: pointer; margin-top: .4rem;
}
.btn-primary:hover { opacity: .9; }

.logout { text-align: center; margin-top: 1.1rem; }
.logout button {
    background: none; border: none; color: #64748b; font-size: .8rem;
    cursor: pointer; text-decoration: underline;
}
</style>
</head>
<body>
@include('partials.login-backdrop')

<div class="card">
    <div class="card-top">
        <img src="{{ asset('images/brand/shulepro-icon-white.png') }}" alt="ShulePRO" class="school-logo">
        <h2>Choose your password</h2>
        <p>One more step before you continue</p>
    </div>

    <div class="card-body">
        @if($needsChildProof)
            <p class="intro">
                Your password is still your phone number, which other people may know.
                To keep your child's information safe, first confirm one of your children,
                then choose a new password.
            </p>
        @else
            <p class="intro">
                You logged in with a temporary password. Choose your own password to continue.
            </p>
        @endif

        @if($errors->any())
            <div class="error-msg" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('password.setup.store') }}">
            @csrf

            @if($needsChildProof)
                <fieldset>
                    <legend>Your child</legend>
                    <div class="form-group">
                        <label for="childAdmissionNo">Admission number</label>
                        <input type="text" id="childAdmissionNo" name="childAdmissionNo"
                               value="{{ old('childAdmissionNo') }}" autocomplete="off" required
                               class="{{ $errors->has('childAdmissionNo') ? 'is-invalid' : '' }}">
                    </div>
                    <div class="form-group">
                        <label for="childDateOfBirth">Date of birth</label>
                        <input type="date" id="childDateOfBirth" name="childDateOfBirth"
                               value="{{ old('childDateOfBirth') }}" required max="{{ now()->toDateString() }}"
                               class="{{ $errors->has('childDateOfBirth') ? 'is-invalid' : '' }}">
                        <p class="hint">As recorded by the school. If you can't complete this, contact the school office.</p>
                    </div>
                </fieldset>
            @endif

            <fieldset>
                @if($needsChildProof)<legend>New password</legend>@endif
                <div class="form-group">
                    <label for="password">New password</label>
                    <input type="password" id="password" name="password" required minlength="8"
                           autocomplete="new-password"
                           class="{{ $errors->has('password') ? 'is-invalid' : '' }}">
                    <p class="hint">At least 8 characters. Not your phone number.</p>
                </div>
                <div class="form-group">
                    <label for="password_confirmation">Confirm new password</label>
                    <input type="password" id="password_confirmation" name="password_confirmation" required
                           autocomplete="new-password">
                </div>
            </fieldset>

            <button type="submit" class="btn-primary">Save and continue</button>
        </form>

        <form method="POST" action="{{ route($isGuardian ? 'guardian.logout' : 'logout') }}" class="logout">
            @csrf
            <button type="submit">Log out</button>
        </form>
    </div>
</div>
</body>
</html>
