<?php

namespace App\Http\Controllers\Research;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\PilotValidationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * External validation report /research/pilot/validation (CLAUDE.md §23 B1): Researcher and host IT.
 */
class PilotValidationController extends Controller
{
    public function index(Request $request, PilotValidationService $validation)
    {
        Gate::authorize('research.view');

        return view('research.pilot_validation', [
            'results' => $validation->latest(),
            'eligible' => $validation->activities()->count(),
            'layout' => $request->user()->role === 'IT' ? 'layouts.it' : 'layouts.ceso',
        ]);
    }

    public function run(PilotValidationService $validation)
    {
        Gate::authorize('research.view');
        try {
            $r = $validation->run();
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Evaluated {$r['counts']['n']} pilot activities"
            . ($r['newly_predicted'] ? " ({$r['newly_predicted']} classified now with the active model)" : '') . '.');
    }

    public function download(Request $request, PilotValidationService $validation)
    {
        Gate::authorize('research.view');
        $data = $validation->latest();
        abort_if($data === null, 404);
        $format = $request->query('format') === 'csv' ? 'csv' : 'json';
        AuditLog::record('ml.pilot_download', null, ['format' => $format]);
        if ($format === 'csv') {
            $rows = PilotValidationService::csvRows($data);

            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                foreach ($rows as $r) {
                    fputcsv($out, $r);
                }
                fclose($out);
            }, 'pilot_results.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(fn () => print(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
            'pilot_results.json', ['Content-Type' => 'application/json']);
    }
}
