<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Services\QrCodeService;

/**
 * Coordinator tools for pilot activities (CLAUDE.md §23 A4-A6): feedback QR code and poster, paper-form encoding,
 * attendance entry. Route group: role:CESO; partner coordinators reach only their institution's activities
 * (global Activity scope → 404 otherwise).
 */
class PilotActivityController extends Controller
{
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
}
