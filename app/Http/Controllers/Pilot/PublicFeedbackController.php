<?php

namespace App\Http\Controllers\Pilot;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use Illuminate\Http\Request;

/**
 * Public QR/link feedback form /f/{token} (CLAUDE.md §23 A4). No login. Shows the activity title only (no
 * institution name). Both research checkboxes start unchecked; feedback is accepted either way and is
 * research-eligible only with both (rule 9). No IP address or user agent is stored with the feedback, and the
 * submission is not audit-logged (the audit log records IP addresses).
 */
class PublicFeedbackController extends Controller
{
    public const COMMENT_MAX = 2000;

    public function show(Request $request, string $token)
    {
        [$activity, $state] = $this->resolve($token);
        if ($state !== 'open') {
            return $this->unavailable($state);
        }
        if ($request->session()->get('feedback_submitted') === $token) {
            return view('public.feedback_thanks');
        }

        return view('public.feedback_form', ['activity' => $activity, 'token' => $token]);
    }

    public function store(Request $request, string $token)
    {
        [$activity, $state] = $this->resolve($token);
        if ($state !== 'open') {
            return $this->unavailable($state);
        }
        // honeypot: bots fill every field; pretend success and store nothing
        if (filled($request->input('website'))) {
            return redirect()->route('public.feedback.show', $token)->with('feedback_submitted', $token);
        }

        $data = $request->validate([
            'rating' => 'required|integer|between:1,5',
            'comment' => 'nullable|string|max:' . self::COMMENT_MAX,
        ]);

        ActivityFeedback::create([
            'activity_id' => $activity->id,
            'user_id' => null,
            'role' => 'Public',
            'source' => 'qr',
            'rating' => (int) $data['rating'],
            'comment' => filled($data['comment'] ?? null) ? trim($data['comment']) : null,
            'consent_research' => $request->boolean('consent_research'),
            'age_confirmed_18' => $request->boolean('age_confirmed_18'),
            'is_synthetic' => false,
        ]);

        return redirect()->route('public.feedback.show', $token)->with('feedback_submitted', $token);
    }

    /**
     * @return array{0: ?Activity, 1: string} state = open | not_yet | unavailable
     */
    private function resolve(string $token): array
    {
        if (!config('ml.pilot_mode') || !preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return [null, 'unavailable'];
        }
        $activity = Activity::withoutGlobalScopes()->where('feedback_token', $token)->first();
        if (!$activity || !$activity->feedback_open_until || now()->gt($activity->feedback_open_until)
            || $activity->archived_at !== null) {
            return [null, 'unavailable'];
        }
        if ($activity->start_date && now()->lt($activity->start_date->copy()->startOfDay())) {
            return [$activity, 'not_yet'];
        }

        return [$activity, 'open'];
    }

    private function unavailable(string $state)
    {
        // identical page for unknown and closed links: nothing reveals whether a token exists
        return response()->view('public.feedback_unavailable', ['notYet' => $state === 'not_yet'], $state === 'not_yet' ? 200 : 404);
    }
}
