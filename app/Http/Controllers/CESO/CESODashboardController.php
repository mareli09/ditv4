<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Services\InsightService;
use Illuminate\Http\Request;

class CESODashboardController extends Controller
{
    protected $insightService;

    public function __construct(InsightService $insightService)
    {
        $this->insightService = $insightService;
    }

    public function index()
    {
        if (auth()->user()->role !== 'CESO') {
            abort(403);
        }

        $user = auth()->user();

        // Partner coordinators / raters: their own institution's pilot overview only (CLAUDE.md §23.1)
        if ($user->isPartner()) {
            return $this->partnerDashboard($user);
        }

        // Gather project statistics
        $projectStats = $this->getProjectStatistics();
        
        // Gather activity statistics
        $activityStats = $this->getActivityStatistics();
        
        // Rule-based ML insights (deterministic rules over stored ML/NLP results)
        $aiInsights = $this->insightService->generate();

        return view('ceso.dashboard', [
            'user' => $user,
            'projectStats' => $projectStats,
            'activityStats' => $activityStats,
            'projects' => Project::with('users')->latest()->take(5)->get(),
            'recentActivities' => Activity::latest()->take(5)->get(),
            'aiInsights' => $aiInsights,
            'mlCharts' => $this->insightService->charts(),
            'interventions' => $this->insightService->interventionList(),
            'showsSynthetic' => Activity::where('is_synthetic', true)->exists(),
            'allProjects' => Project::all(),
            'allActivities' => Activity::all(),
            'allFeedback' => ActivityFeedback::latest()->take(10)->get()
        ]);
    }

    /**
     * Partner dashboard: activities of the user's institution (the Activity scope applies), no ML results.
     */
    private function partnerDashboard($user)
    {
        $activities = Activity::query()->latest('start_date')->get();
        $today = now()->startOfDay();

        return view('ceso.partner_dashboard', [
            'institution' => $user->partnerInstitution,
            'counts' => [
                'total' => $activities->count(),
                'upcoming' => $activities->filter(fn ($a) => $a->start_date && $a->start_date->gte($today))->count(),
                'completed' => $activities->filter(fn ($a) => $a->isCompleted())->count(),
                'feedback' => ActivityFeedback::count(),
            ],
            'activities' => $activities->take(10),
            // §23 A6 reminder: pilot activities whose last day has come and that still have no attendance count
            'attendanceDue' => $activities->filter(fn ($a) => $a->isPilot() && $a->attendance_count === null && $a->attendanceOpen())
                ->sortBy(fn ($a) => $a->lastDay())->values(),
            // §23 A7 reminder: completed pilot activities this rater has not rated yet (no final label, < 2 ratings)
            'ratingDue' => Activity::completed()->pilot()->whereDoesntHave('label')
                ->whereDoesntHave('labelRatings', fn ($q) => $q->where('rater_id', $user->id))
                ->has('labelRatings', '<', 2)
                ->orderBy('end_date')->get(),
        ]);
    }

    /**
     * Get project statistics
     */
    private function getProjectStatistics()
    {
        $projects = Project::all();

        return [
            'total' => $projects->count(),
            'active' => $projects->where('status', 'Ongoing')->count(),
            'completed' => $projects->where('status', 'Completed')->count(),
            'proposed' => $projects->where('status', 'Proposed')->count(),
            'totalMembers' => $projects->sum(function ($project) {
                return $project->users()->count();
            })
        ];
    }

    /**
     * Get activity statistics
     */
    private function getActivityStatistics()
    {
        $activities = Activity::withoutGlobalScopes()->get();
        $now = now();

        $upcoming = $activities->filter(function ($activity) use ($now) {
            return $activity->start_date && $activity->start_date > $now;
        })->count();

        $ongoing = $activities->filter(function ($activity) use ($now) {
            return $activity->start_date && 
                   $activity->start_date <= $now && 
                   (!$activity->end_date || $activity->end_date >= $now) &&
                   !$activity->archived_at;
        })->count();

        $completed = $activities->filter(function ($activity) {
            return $activity->archived_at || 
                   ($activity->end_date && $activity->end_date < now());
        })->count();

        $feedback = ActivityFeedback::all();
        $avgRating = $feedback->count() > 0 ? $feedback->avg('rating') : 0;

        return [
            'total' => $activities->count(),
            'upcoming' => $upcoming,
            'ongoing' => $ongoing,
            'completed' => $completed,
            'totalParticipants' => $activities->sum(function ($activity) {
                return $activity->participants()->count();
            }),
            'avgRating' => round($avgRating, 2),
            'totalFeedback' => $feedback->count()
        ];
    }
}
