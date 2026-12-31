<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Models\User;
use App\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use App\Support\PhoneNumber;
use Spatie\Permission\Models\Role;

class StaffController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view staff')->only('index');
        $this->middleware('permission:create staff')->only(['create', 'store']);
        $this->middleware('permission:edit staff')->only(['edit', 'update']);
        $this->middleware('permission:delete staff')->only('destroy');
    }

    // List staff with departments & user (roles will be accessed via user)
    public function index()
    {
        $staffs = Staff::with('department', 'user.roles')->paginate(10);
        return view('staff.index', compact('staffs'));
    }

    // Show create staff form
    public function create()
    {
        $departments = Department::all();
        $roles = Role::all();
        $banks = \App\Support\FeeBanks::all();
        return view('staff.create', compact('departments', 'roles', 'banks'));
    }

    // Store new staff
    public function store(Request $request)
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;

        $request->validate([
            'first_name'    => 'required|string',
            'last_name'     => 'required|string',
            // Email is optional: staff with none sign in by phone (below).
            'email'         => 'nullable|email|unique:users,email',
            'phone'         => 'required|string',
            'department_id' => 'required|exists:departments,id',
            'position'      => 'nullable|string',
            'photo'         => 'nullable|image|max:2048',
            'roles'         => 'required|array',
            'roles.*'       => 'exists:roles,name',
            'fee_bank'      => ['nullable', Rule::in(\App\Support\FeeBanks::codes())],
            'basic_salary'  => 'required|numeric|min:0',
            'hire_date'     => 'required|date|before_or_equal:today',
            'biometric_id'  => ['nullable', 'string', 'max:50', Rule::unique('staff', 'biometric_id')->where('school_id', $schoolId)],
        ]);

        // Create user — default password is the staff member's own phone
        // number, so it's something they already know and can be told
        // plainly ("your phone number") without a separate secret to share.
        // When no email is given, build a unique placeholder from the phone
        // (like guardians get); the staff member then signs in by phone.
        $loginEmail = $this->resolveEmail($request->email, $request->phone);

        $user = User::create([
            'first_name' => $request->first_name,
            'last_name'  => $request->last_name,
            'name'       => $request->first_name . ' ' . $request->last_name,
            'email'      => $loginEmail,
            'password'   => Hash::make($request->phone),
            'phone'      => $request->phone,
            'fee_bank'   => $request->input('fee_bank') ?: null,
        ]);

        // Assign roles to user
        $user->syncRoles($request->roles);

        // Handle photo
        $photoPath = $request->hasFile('photo') ? $request->file('photo')->store('schools/'.($schoolId ?? 'unassigned').'/staff', 'public') : null;

        // Create staff record
        Staff::create([
            'first_name'    => $request->first_name,
            'last_name'     => $request->last_name,
            'email'         => $loginEmail,
            'phone'         => $request->phone,
            'department_id' => $request->department_id,
            'position'      => $request->position,
            'photo'         => $photoPath,
            'user_id'       => $user->id,
            'basic_salary'  => $request->basic_salary,
            'hire_date'     => $request->hire_date,
            'biometric_id'  => $request->biometric_id,
        ]);

        return redirect()->route('staff.index')
                         ->with('success', 'Staff created successfully.')
                         ->with('new_staff_credentials', [
                             'name'        => $user->name,
                             'email'       => $this->isPlaceholderEmail($user->email) ? null : $user->email,
                             'phone'       => $user->phone,
                             'password'    => $request->phone,
                             'password_note' => 'their phone number',
                             'school_code' => app()->bound('currentSchool') ? app('currentSchool')->slug : null,
                         ]);
    }

    // Show edit form
    public function edit(Staff $staff)
    {
        // Eager load user relationship
        $staff->load('user');
        
        $departments = Department::all();
        $roles = Role::all();
        
        // Get the user's current role names as an array (for checkboxes)
        $userRoles = $staff->user ? $staff->user->roles->pluck('name')->toArray() : [];
        
        $banks = \App\Support\FeeBanks::all();

        // Hide the generated placeholder so the box looks empty for staff with no email.
        $emailValue = $this->isPlaceholderEmail($staff->email) ? '' : $staff->email;

        return view('staff.edit', compact('staff', 'departments', 'roles', 'userRoles', 'banks', 'emailValue'));
    }

    // Update staff
    public function update(Request $request, Staff $staff)
    {
        $request->validate([
            'first_name'    => 'required|string',
            'last_name'     => 'required|string',
            // Email is optional: staff with none sign in by phone (below).
            'email'         => 'nullable|email|unique:users,email,' . $staff->user_id,
            'phone'         => 'required_without:email|string',
            'department_id' => 'required|exists:departments,id',
            'position'      => 'nullable|string',
            'photo'         => 'nullable|image|max:2048',
            'roles'         => 'required|array',
            'roles.*'       => 'exists:roles,name',
            'fee_bank'      => ['nullable', Rule::in(\App\Support\FeeBanks::codes())],
            'basic_salary'  => 'required|numeric|min:0',
            'hire_date'     => 'required|date|before_or_equal:today',
            'biometric_id'  => ['nullable', 'string', 'max:50', Rule::unique('staff', 'biometric_id')->where('school_id', $staff->school_id)->ignore($staff->id)],
            // Optional: an admin may set a new login password here (the staff
            // Edit page has no other way to reset it). Left blank, the
            // password is untouched. "confirmed" needs password_confirmation.
            'password'      => ['nullable', 'confirmed', Password::min(8)],
        ]);

        // When the email is left blank, keep/make a phone-based placeholder so
        // staff with no email still have an account and sign in by phone.
        $loginEmail = $this->resolveEmail($request->email, $request->phone, $staff->user_id, $staff->id);

        // Update user info
        $passwordWasReset = false;
        if ($staff->user) {
            $userData = [
                'first_name' => $request->first_name,
                'last_name'  => $request->last_name,
                'name'       => $request->first_name . ' ' . $request->last_name,
                'email'      => $loginEmail,
                // The account keeps the same number as the staff record, so
                // an old number left on the account is never used again.
                'phone'      => $request->filled('phone') ? $request->phone : null,
                'fee_bank'   => $request->input('fee_bank') ?: null,
            ];

            // Only when the admin typed a new password (the User model's
            // 'hashed' cast hashes it); blank leaves the current one in place.
            if ($request->filled('password')) {
                $userData['password'] = $request->password;
                $passwordWasReset = true;
            }

            $staff->user->update($userData);

            // Sync roles
            $staff->user->syncRoles($request->roles);
        }

        // Handle photo
        $photoPath = $staff->photo;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store("schools/{$staff->school_id}/staff", 'public');
        }

        // Update staff record
        $staff->update([
            'first_name'    => $request->first_name,
            'last_name'     => $request->last_name,
            'email'         => $loginEmail,
            'phone'         => $request->phone,
            'department_id' => $request->department_id,
            'position'      => $request->position,
            'photo'         => $photoPath,
            'basic_salary'  => $request->basic_salary,
            'hire_date'     => $request->hire_date,
            'biometric_id'  => $request->biometric_id,
        ]);

        $redirect = redirect()->route('staff.index')
                              ->with('success', 'Staff updated successfully.' . ($passwordWasReset ? ' A new login password was set.' : ''));

        if ($passwordWasReset) {
            $redirect->with('new_staff_credentials', [
                'name'          => $staff->user->name,
                'email'         => $this->isPlaceholderEmail($staff->user->email) ? null : $staff->user->email,
                'phone'         => $staff->user->phone,
                'password'      => $request->password,
                'password_note' => null,
                'school_code'   => app()->bound('currentSchool') ? app('currentSchool')->slug : null,
            ]);
        }

        return $redirect;
    }

    // Delete staff
    public function destroy(Staff $staff)
    {
        if ($staff->user) {
            $staff->user->delete();
        }

        $staff->delete();

        return redirect()->route('staff.index')->with('success', 'Staff deleted successfully.');
    }
    /**
     * The email to store for a staff login. The one the admin typed, or —
     * when they leave it blank for staff who have no email — a unique
     * placeholder built from the phone (staff.0712...@staff.<slug>.local),
     * exactly like the placeholder guardians get. Those staff then sign in
     * with their phone number instead of an email.
     */
    private function resolveEmail(?string $email, ?string $phone, ?int $ignoreUserId = null, ?int $ignoreStaffId = null): string
    {
        $email = trim((string) $email);
        if ($email !== '') {
            return $email;
        }

        $key = PhoneNumber::key((string) $phone) ?? preg_replace('/\\D/', '', (string) $phone);
        $slug = app()->bound('currentSchool') ? app('currentSchool')->slug : 'school';
        $base = "staff.0{$key}";
        $suffix = "@staff.{$slug}.local";
        $candidate = $base . $suffix;
        for ($n = 2; $this->emailTaken($candidate, $ignoreUserId, $ignoreStaffId); $n++) {
            $candidate = "{$base}.{$n}{$suffix}";
        }

        return $candidate;
    }

    /** Whether an email is a generated placeholder, not a real address. */
    private function isPlaceholderEmail(?string $email): bool
    {
        return (bool) preg_match('/@staff\\.[^@]+\\.local$/i', (string) $email);
    }

    /** Whether this email is already used by another user or staff record. */
    private function emailTaken(string $email, ?int $ignoreUserId, ?int $ignoreStaffId): bool
    {
        $userQuery = User::withoutSchoolScope()->where('email', $email);
        if ($ignoreUserId) {
            $userQuery->where('id', '!=', $ignoreUserId);
        }

        $staffQuery = Staff::withoutGlobalScope('school')->where('email', $email);
        if ($ignoreStaffId) {
            $staffQuery->where('id', '!=', $ignoreStaffId);
        }

        return $userQuery->exists() || $staffQuery->exists();
    }
}
