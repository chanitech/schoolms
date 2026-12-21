<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\School;
use App\Services\YearEndPromotion;
use Illuminate\Http\Request;

/**
 * Students → Promotion: moves every class up for the new year and graduates
 * the top class (see YearEndPromotion), checked first, with an undo.
 */
class PromotionController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:manage promotions');
    }

    private function promotion(): YearEndPromotion
    {
        /** @var School $school */
        $school = app('currentSchool');

        return new YearEndPromotion($school);
    }

    public function index()
    {
        $promotion = $this->promotion();
        $classes = $promotion->classes();
        $sessions = AcademicSession::orderByDesc('start_date')->get();
        $current = AcademicSession::current();

        // The session after the current one, when the school has made it.
        $nextSession = $current
            ? $sessions->filter(fn ($s) => $s->start_date && $current->start_date && $s->start_date->gt($current->start_date))->sortBy('start_date')->first()
            : null;

        return view('promotion.index', [
            'classes' => $classes,
            'defaults' => $classes->mapWithKeys(fn ($c) => [$c->id => $promotion->defaultMove($c, $classes)]),
            'sessions' => $sessions,
            'current' => $current,
            'nextSession' => $nextSession,
            'last' => $promotion->last(),
        ]);
    }

    public function run(Request $request)
    {
        $data = $request->validate([
            'to_session_id' => 'required|integer',
            'moves' => 'array',
            'moves.*' => 'string|max:20',
            'keep' => 'nullable|string|max:5000',
            'check_only' => 'nullable|boolean',
        ]);

        $to = AcademicSession::findOrFail($data['to_session_id']);
        $keep = preg_split('/[\s,;]+/', (string) ($data['keep'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $save = ! $request->boolean('check_only');

        $report = $this->promotion()->run($to, $data['moves'] ?? [], $keep, $save, $request->user()?->id);
        $report['saved'] = $save && $report['problems'] === [];

        return redirect()->route('promotion.index')->withInput()->with('promotion_report', $report);
    }

    public function undo()
    {
        $last = $this->promotion()->undo();

        return redirect()->route('promotion.index')->with(
            $last ? 'success' : 'error',
            $last
                ? 'Undone: '.count($last['students'])." students are back in the class they were in before the move to {$last['session']}."
                : 'There is no move to undo.'
        );
    }
}
