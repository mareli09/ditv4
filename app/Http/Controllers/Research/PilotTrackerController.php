<?php

namespace App\Http\Controllers\Research;

use App\Http\Controllers\Controller;
use App\Services\PilotTrackerService;
use Illuminate\Http\Request;

/**
 * Pilot tracker /research/pilot (CLAUDE.md §23 A8). Researcher and host IT see every institution; a partner
 * coordinator sees only their own institution's row. Host CESO staff are not part of the pilot (403).
 */
class PilotTrackerController extends Controller
{
    public function index(Request $request, PilotTrackerService $tracker)
    {
        $user = $request->user();
        $full = !$user->isPartner() && in_array($user->role, ['Researcher', 'IT'], true);
        abort_unless($full || ($user->isPartner() && $user->role === 'CESO'), 403);

        $ids = $full ? null : [(int) $user->partner_institution_id];
        $rows = $tracker->rows($ids);

        return view('research.pilot', [
            'rows' => $rows,
            'totals' => $tracker->totals($rows),
            'programTypes' => $tracker->programTypes($ids),
            'codes' => $rows->pluck('code')->all(),
            'full' => $full,
            'layout' => $user->role === 'IT' ? 'layouts.it' : 'layouts.ceso',
        ]);
    }

    /** B5: dated ZIP of every validation result with a SHA-256 manifest (Researcher and host IT only). */
    public function bundle(\App\Services\ValidationBundleService $bundles)
    {
        \Illuminate\Support\Facades\Gate::authorize('research.view');
        try {
            $b = $bundles->build();
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return response()->download($b['path'], $b['name'], ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
