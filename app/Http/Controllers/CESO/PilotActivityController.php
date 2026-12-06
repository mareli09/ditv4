<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Services\QrCodeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Coordinator tools for pilot activities (CLAUDE.md §23 A4-A6): feedback QR code and poster, paper-form encoding,
 * attendance entry. Route group: role:CESO; partner coordinators reach only their institution's activities
 * (global Activity scope → 404 otherwise).
 */
class PilotActivityController extends Controller
{
    public const PAPER_ROWS = 10;

    /** QR code + printable A5 poster for the public feedback link. */
    public function qr(Activity $activity, QrCodeService $qr)
    {
        abort_unless($activity->isPilot() && $activity->feedback_token, 404, 'QR feedback links exist only for pilot activities.');

        $url = route('public.feedback.show', $activity->feedback_token);
        $qrImage = null;
        $qrError = null;
        try {
            $qrImage = $qr->dataUri($url);
        } catch (\Throwable $e) {
            report($e);
            $qrError = 'The QR code could not be generated (Python unavailable). Share the link instead, or ask IT to check ML health.';
        }

        return view('ceso.pilot.qr_poster', compact('activity', 'url', 'qrImage', 'qrError'));
    }

    /** A5: encode paper feedback forms (same notice and two checkboxes as the online form). */
    public function paperForm(Activity $activity)
    {
        $this->ensurePilot($activity);

        return view('ceso.pilot.paper_feedback', [
            'activity' => $activity,
            'started' => $this->hasStarted($activity),
            'encoded' => $activity->feedback()->where('source', 'paper')->with('encoder:id,name')->latest('id')->get(),
            'rows' => self::PAPER_ROWS,
        ]);
    }

    public function paperStore(Request $request, Activity $activity)
    {
        $this->ensurePilot($activity);
        if (!$this->hasStarted($activity)) {
            throw ValidationException::withMessages(['rows' => 'Paper forms can be encoded once the activity has started.']);
        }

        $request->validate([
            'rows' => 'required|array|max:50',
            'rows.*.rating' => 'nullable|integer|between:1,5',
            'rows.*.comment' => 'nullable|string|max:2000',
            'rows.*.age_confirmed_18' => 'nullable|boolean',
            'rows.*.consent_research' => 'nullable|boolean',
        ]);

        $rows = collect($request->input('rows'))
            ->filter(fn ($r) => filled($r['rating'] ?? null) || filled(trim((string) ($r['comment'] ?? ''))))
            ->values();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['rows' => 'Enter at least one form (a rating or a comment).']);
        }

        DB::transaction(function () use ($rows, $activity, $request) {
            foreach ($rows as $r) {
                $comment = trim((string) ($r['comment'] ?? ''));
                $feedback = ActivityFeedback::create([
                    'activity_id' => $activity->id,
                    'user_id' => null,
                    'role' => 'Public',
                    'source' => 'paper',
                    'encoded_by' => $request->user()->id,
                    'rating' => filled($r['rating'] ?? null) ? (int) $r['rating'] : null,
                    'comment' => $comment !== '' ? $comment : null,
                    'age_confirmed_18' => filter_var($r['age_confirmed_18'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'consent_research' => filter_var($r['consent_research'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'is_synthetic' => false,
                ]);
                AuditLog::record('pilot.paper_feedback', $feedback, [
                    'activity_id' => $activity->id,
                    'research_eligible' => $feedback->isResearchEligible(),
                ]);
            }
        });

        return redirect()->route('ceso.activities.paper-feedback', $activity)
            ->with('success', $rows->count() . ' paper ' . str('form')->plural($rows->count()) . ' encoded.');
    }

    /** A6: actual number of participants, entered by the coordinator after the activity (corrections allowed, audited). */
    public function attendance(Request $request, Activity $activity)
    {
        $this->ensurePilot($activity);
        if (!$activity->attendanceOpen()) {
            throw ValidationException::withMessages(['attendance_count' => 'Attendance can be entered from the last day of the activity.']);
        }
        $data = $request->validate(['attendance_count' => 'required|integer|min:0|max:100000']);

        $previous = $activity->attendance_count;
        $activity->forceFill([
            'attendance_count' => (int) $data['attendance_count'],
            'attendance_entered_at' => now(),
            'attendance_entered_by' => $request->user()->id,
        ])->save();
        AuditLog::record('pilot.attendance', $activity, ['previous' => $previous, 'attendance_count' => (int) $data['attendance_count']]);

        return back()->with('success', 'Attendance saved: ' . number_format((int) $data['attendance_count']) . ' participants.');
    }

    private function ensurePilot(Activity $activity): void
    {
        abort_unless($activity->isPilot(), 404, 'Paper-form encoding is for pilot activities.');
    }

    private function hasStarted(Activity $activity): bool
    {
        return $activity->start_date !== null && $activity->start_date->lte(now()->endOfDay());
    }
}
