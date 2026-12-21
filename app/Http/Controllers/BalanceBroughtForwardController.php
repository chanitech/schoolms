<?php

namespace App\Http\Controllers;

use App\Models\StudentBill;
use App\Services\BalanceBroughtForwardImport;
use Illuminate\Http\Request;
use Throwable;

/**
 * Finance → Balances brought forward: the accountant uploads the year-end
 * balances (one row per student) and ShulePRO turns them into "brought
 * forward" bills. "Check only" reports without saving.
 */
class BalanceBroughtForwardController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:create student bills');
    }

    public function index()
    {
        $years = StudentBill::whereNotNull('carried_from_year')
            ->selectRaw('carried_from_year as year, COUNT(*) as students, SUM(CASE WHEN total_amount > 0 THEN total_amount ELSE 0 END) as debts, SUM(CASE WHEN total_amount < 0 THEN -total_amount ELSE 0 END) as credits')
            ->groupBy('carried_from_year')->orderByDesc('carried_from_year')->get();

        return view('finance.balances.index', [
            'years' => $years,
            'defaultYear' => BalanceBroughtForwardImport::defaultYear(),
            'report' => session('report'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'file' => 'required|file|max:5120',
            'year' => 'required|integer|min:2020|max:2100',
            'check_only' => 'nullable|boolean',
        ]);

        try {
            $rows = BalanceBroughtForwardImport::readFile(
                $request->file('file')->getRealPath(),
                $request->file('file')->getClientOriginalExtension()
            );
        } catch (Throwable $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        $report = BalanceBroughtForwardImport::run(app('currentSchool'), (int) $data['year'], $rows, ! $request->boolean('check_only'));
        $report['year'] = (int) $data['year'];

        return redirect()->route('finance.balances.index')->with('report', $report);
    }
}
