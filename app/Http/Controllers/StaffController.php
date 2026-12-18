<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Models\User;
use App\Models\Department;
use App\Support\TemporaryPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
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
        return view('staff.create', compact('departments', 'roles'));
    }

    // Store new staff
    public function store(Request $request)
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;

        $request->validate([
            'first_name'    => 'required|string',
            'last_name'     => 'required|string',
            'email'         => 'required|email|unique:users,email',
            'phone'         => 'required|string',
            'department_id' => 'required|exists:departments,id',
            'position'      => 'nullable|string',
            'photo'         => 'nullable|image|max:2048',
            'roles'         => 'required|array',
            'roles.*'       => 'exists:roles,name',
            'basic_salary'  => 'required|numeric|min:0',
            'hire_date'     => 'required|date|before_or_equal:today',
            'biometric_id'  => ['nullable', 'string', 'max:50', Rule::unique('staff', 'biometric_id')->where('school_id', $schoolId)],
        ]);

        // Create user with a random temporary password — never the phone
        // number, which anyone can know. They choose their own password the
        // first time they log in.
        $temporaryPassword = TemporaryPassword::generate();

        $user = User::create([
            'first_name' => $request->first_name,
            'last_name'  => $request->last_name,
            'name'       => $request->first_name . ' ' . $request->last_name,
            'email'      => $request->email,
            'password'   => Hash::make($temporaryPassword),
        ]);
        $user->forceFill(['must_change_password' => true])->save();

        // Assign roles to user
        $user->syncRoles($request->roles);

        // Handle photo
        $photoPath = $request->hasFile('photo') ? $request->file('photo')->store('schools/'.($schoolId ?? 'unassigned').'/staff', 'public') : null;

        // Create staff record
        Staff::create([
            'first_name'    => $request->first_name,
            'last_name'     => $request->last_name,
            'email'         => $request->email,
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
                             'email'       => $user->email,
                             'password'    => $temporaryPassword,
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
        
        return view('staff.edit', compact('staff', 'departments', 'roles', 'userRoles'));
    }

    // Update staff
    public function update(Request $request, Staff $staff)
    {
        $request->validate([
            'first_name'    => 'required|string',
            'last_name'     => 'required|string',
            'email'         => 'required|email|unique:users,email,' . $staff->user_id,
            'phone'         => 'nullable|string',
            'department_id' => 'required|exists:departments,id',
            'position'      => 'nullable|string',
            'photo'         => 'nullable|image|max:2048',
            'roles'         => 'required|array',
            'roles.*'       => 'exists:roles,name',
            'basic_salary'  => 'required|numeric|min:0',
            'hire_date'     => 'required|date|before_or_equal:today',
            'biometric_id'  => ['nullable', 'string', 'max:50', Rule::unique('staff', 'biometric_id')->where('school_id', $staff->school_id)->ignore($staff->id)],
        ]);

        // Update user info
        if ($staff->user) {
            $staff->user->update([
                'first_name' => $request->first_name,
                'last_name'  => $request->last_name,
                'name'       => $request->first_name . ' ' . $request->last_name,
                'email'      => $request->email,
            ]);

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
            'email'         => $request->email,
            'phone'         => $request->phone,
            'department_id' => $request->department_id,
            'position'      => $request->position,
            'photo'         => $photoPath,
            'basic_salary'  => $request->basic_salary,
            'hire_date'     => $request->hire_date,
            'biometric_id'  => $request->biometric_id,
        ]);

        return redirect()->route('staff.index')->with('success', 'Staff updated successfully.');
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
}