<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use Illuminate\Http\Request;

class CommunityActivityController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        // Fetch activities where the user has not submitted feedback
        $activities = Activity::whereDoesntHave('feedback', function ($query) use ($user) {
            $query->where('user_id', $user->id);
        })->whereNull('archived_at')->paginate(10);

        return view('community.activities', compact('activities'));
    }

    public function joinWithCode(Request $request)
    {
        $validated = $request->validate([
            'entry_code' => 'required|string|size:6',
        ]);

        $activity = Activity::where('entry_code', strtoupper($validated['entry_code']))
                            ->active()
                            ->first();

        if (!$activity) {
            return back()->withErrors(['Invalid entry code. Please check and try again.']);
        }

        $user = auth()->user();

        // Check if user already joined
        if ($activity->participants()->where('user_id', $user->id)->exists()) {
            return back()->withErrors(['You have already joined this activity.']);
        }

        // Add user as participant
        $activity->participants()->create([
            'user_id' => $user->id,
            'participant_type' => 'community',
        ]);

        return redirect()->route('community.activities.show', $activity->id)
                        ->with('success', 'You have successfully joined the activity!');
    }

    public function show(Activity $activity)
    {
        return view('community.activity_details', compact('activity'));
    }

    public function submitFeedback(Request $request, Activity $activity)
    {
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'required|string|max:1000',
        ]);

        // Check if the user has already submitted feedback
        $user = auth()->user();
        if (!$activity->hasParticipant($user)) {
            return back()->withErrors(['Only participants can give feedback. Join this activity with the entry code from the organizers first.']);
        }

        if ($activity->feedback()->where('user_id', $user->id)->exists()) {
            return back()->withErrors(['You have already submitted feedback for this activity.']);
        }

        // Save feedback
        $activity->feedback()->create([
            'user_id' => $user->id,
            'rating' => $validated['rating'],
            'comment' => $validated['comment'],
            'consent_research' => $request->boolean('consent_research'),
            'age_confirmed_18' => $request->boolean('age_confirmed_18'),
        ]);

        return back()->with('success', 'Thank you for your feedback!');
    }

    public function myActivities()
    {
        $user = auth()->user();
        $activities = $user->joinedActivities()->with('feedback')->get();

        return view('community.my-activities', compact('activities'));
    }
}