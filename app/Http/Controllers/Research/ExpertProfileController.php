<?php

namespace App\Http\Controllers\Research;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ExpertRating;
use App\Models\ValidationProfile;
use App\Services\ExpertValidationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Expert validation profiles /research/profiles (CLAUDE.md §23 B3): Researcher and host IT.
 */
class ExpertProfileController extends Controller
{
    public function index(Request $request, ExpertValidationService $service)
    {
        Gate::authorize('research.view');

        return view('research.profiles', [
            'profiles' => ValidationProfile::withCount('ratings')->orderBy('profile_code')->get(),
            'report' => ValidationProfile::exists() ? $service->report() : null,
            'sourceRun' => $service->sourceRun(),
            'hasRatings' => ExpertRating::exists(),
            'expertCodes' => $service->expertCodes(),
            'layout' => $request->user()->role === 'IT' ? 'layouts.it' : 'layouts.ceso',
        ]);
    }

    public function make(Request $request, ExpertValidationService $service)
    {
        Gate::authorize('research.view');
        $force = $request->boolean('force');
        if ($force) {
            $request->validate(['confirm' => 'required|in:REBUILD'], ['confirm.in' => 'Type REBUILD to replace profiles that already have expert ratings.']);
        }
        try {
            $r = $service->make($force);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
        $msg = "Created {$r['profiles']} profiles from the holdout set of run " . substr($r['run_id'], 0, 8) . '.';
        if ($r['shortfall']) {
            $msg .= ' Fewer than ' . $r['per_class'] . ' holdout activities for: '
                . collect($r['shortfall'])->map(fn ($n, $c) => "{$c} ({$n})")->implode(', ') . '.';
        }

        return back()->with('success', $msg);
    }

    /** Printable cards, one profile per page (print or "Save as PDF" from the browser). */
    public function cards(ExpertValidationService $service)
    {
        Gate::authorize('research.view');
        $profiles = ValidationProfile::orderBy('profile_code')->get();
        abort_if($profiles->isEmpty(), 404);
        AuditLog::record('validation.cards', null, ['profiles' => $profiles->count()]);

        return view('research.profile_cards', ['profiles' => $profiles]);
    }

    /** Rating sheet (CSV, opens in Excel) for one expert code. */
    public function sheet(Request $request, ExpertValidationService $service)
    {
        Gate::authorize('research.view');
        $expert = strtoupper((string) $request->input('expert', 'E1'));
        abort_unless(in_array($expert, $service->expertCodes(), true), 404);
        $codes = ValidationProfile::orderBy('profile_code')->pluck('profile_code');
        abort_if($codes->isEmpty(), 404);

        return response()->streamDownload(function () use ($codes, $expert) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ExpertValidationService::SHEET_COLUMNS);
            foreach ($codes as $code) {
                fputcsv($out, [$expert, $code, '', '', '', '', '']);
            }
            fclose($out);
        }, "4ceso_rating_sheet_{$expert}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function import(Request $request, ExpertValidationService $service)
    {
        Gate::authorize('research.view');
        $request->validate(['sheet' => 'required|file|mimes:csv,txt|max:2048']);
        $r = $service->import($request->file('sheet')->getRealPath(), $request->user());
        if ($r['errors']) {
            return back()->with('error', 'Nothing was imported: fix the rows below and upload the sheet again.')
                ->with('import_errors', $r['errors']);
        }

        return back()->with('success', "Imported {$r['imported']} ratings (" . implode(', ', $r['experts']) . ').');
    }

    public function report(ExpertValidationService $service)
    {
        Gate::authorize('research.view');
        abort_unless(ValidationProfile::exists(), 404);
        $report = $service->report();
        AuditLog::record('validation.download', null, ['type' => 'expert_report']);

        return response()->streamDownload(function () use ($report) {
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }, '4ceso_expert_validation.json', ['Content-Type' => 'application/json']);
    }
}
