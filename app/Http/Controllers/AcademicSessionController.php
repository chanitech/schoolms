<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AcademicSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;


class AcademicSessionController extends Controller
{

     public function __construct()
    {
        $this->middleware('permission:view sessions')->only(['index']);
        $this->middleware('permission:create sessions')->only(['create', 'store']);
        $this->middleware('permission:edit sessions')->only(['edit', 'update', 'makeCurrent']);
        $this->middleware('permission:delete sessions')->only(['destroy']);
    }
    /**
     * Display a listing of sessions.
     */
    public function index()
    {
        $sessions = AcademicSession::orderBy('start_date', 'desc')->paginate(10);
        $currentSession = AcademicSession::where('is_current', true)->first();

        return view('sessions.index', compact('sessions', 'currentSession'));
    }

    /**
     * Show the form for creating a new session.
     */
    public function create()
    {
        return view('sessions.create');
    }

    /**
     * Store a newly created session in storage.
     */
    public function store(Request $request)
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;

        $validated = $request->validate([
            'name' => ['required', Rule::unique('academic_sessions', 'name')->where('school_id', $schoolId)],
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        // A ticked box arrives as "on" (or "1"); the boolean rule refused "on"
        // without showing why, so ticking "current" never saved.
        $session = AcademicSession::create($validated + ['is_current' => false]);

        if ($request->boolean('is_current')) {
            $this->setCurrent($session);
        }

        return redirect()->route('sessions.index')->with('success', 'Academic session created successfully.');
    }

    /**
     * Show the form for editing the specified session.
     */
    public function edit(AcademicSession $session)
    {
        return view('sessions.edit', compact('session'));
    }

    /**
     * Update the specified session in storage.
     */
    public function update(Request $request, AcademicSession $session)
    {
        $schoolId = app()->bound('currentSchool') ? app('currentSchool')->id : null;

        $validated = $request->validate([
            'name' => ['required', Rule::unique('academic_sessions', 'name')->ignore($session->id)->where('school_id', $schoolId)],
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $session->update($validated);

        // A session stops being current only when another one is made
        // current, so the school is never left without one.
        if ($request->boolean('is_current') && ! $session->is_current) {
            $this->setCurrent($session);
        }

        return redirect()->route('sessions.index')->with('success', 'Academic session updated successfully.');
    }

    /**
     * Remove the specified session from storage.
     */
    public function destroy(AcademicSession $session)
    {
        if ($session->is_current) {
            return redirect()->route('sessions.index')
                ->with('error', "{$session->name} is the current session. Make another session current before deleting it.");
        }

        $session->delete();
        return redirect()->route('sessions.index')->with('success', 'Academic session deleted successfully.');
    }

    /**
     * Make this session the school's current one.
     */
    public function makeCurrent(AcademicSession $session)
    {
        $this->setCurrent($session);

        return redirect()->route('sessions.index')->with('success', "{$session->name} is now the current session.");
    }

    /**
     * One current session per school: the others (this school's only, by the
     * school scope) stop being current. Saving the model clears the cached
     * AcademicSession::current().
     */
    private function setCurrent(AcademicSession $session): void
    {
        DB::transaction(function () use ($session) {
            AcademicSession::where('is_current', true)->where('id', '!=', $session->id)->update(['is_current' => false]);
            $session->forceFill(['is_current' => true])->save();
        });
    }
}
