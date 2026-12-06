<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\User;
use App\Models\Project;
use App\Models\AuditLog;
use App\Models\MlForecast;
use App\Support\Blinding;
use App\Jobs\CreateForecastJob;
use App\Models\PartnerInstitution;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CESOActivityController extends Controller
{
    public function create()
    {
        if (auth()->user()->role !== 'CESO') {
            abort(403);
        }

        [$faculty, $staff, $students, $community] = self::participantPickers();

        $projects = Project::active()->orderBy('title')->get(['id', 'title']);

        return view('ceso.create_activity', compact('faculty', 'staff', 'students', 'community', 'projects'));
    }

    public function store(Request $request)
    {
        if (auth()->user()->role !== 'CESO') {
            abort(403);
        }

        // Pilot registration by a partner coordinator (CLAUDE.md §23 A2)
        $institution = auth()->user()->partnerInstitution;
        if ($institution && !config('ml.pilot_mode')) {
            return back()->withInput()->withErrors(['The pilot is closed: new pilot activities cannot be registered.']);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'venue' => 'nullable|string|max:255',
            // protocol: a pilot activity is registered before it takes place
            'start_date' => $institution ? 'required|date|after_or_equal:today' : 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'start_time' => 'nullable',
            'end_time' => 'nullable',
            'conducted_by' => 'nullable|string',
            'fee' => 'nullable|numeric',
            'description' => 'nullable|string',
            ...self::outreachRules($institution),
            'invited_faculty_ids' => 'nullable|array',
            'invited_faculty_ids.*' => 'exists:users,id',
            'invited_staff_ids' => 'nullable|array',
            'invited_staff_ids.*' => 'exists:users,id',
            'invited_student_ids' => 'nullable|array',
            'invited_student_ids.*' => 'exists:users,id',
            'invited_community_ids' => 'nullable|array',
            'invited_community_ids.*' => 'exists:users,id',
            'invited_other_names' => 'nullable|array',
            'invited_other_names.*' => 'string|max:255',
        ]);

        $validated['institution_code'] = $validated['institution_code'] ?? null ?: config('ml.institution_code');
        $pilot = [];
        if ($institution) {
            self::assertNotStarted($validated);
            // partner activities always belong to the coordinator's institution, identified only by its code;
            // participants answer the public feedback form, so the host's user directory is never used
            $validated = collect($validated)->except(['invited_faculty_ids', 'invited_staff_ids', 'invited_student_ids',
                'invited_community_ids', 'invited_other_names'])->all();
            $pilot = [
                'partner_institution_id' => $institution->id,
                'institution_code' => $institution->code,
                'data_source' => 'pilot',
                'is_synthetic' => false,
                'registered_at' => now(),
                'feedback_token' => Activity::generateFeedbackToken(),
            ];
        }

        $activity = Activity::create(array_merge(
            collect($validated)->except(['invited_faculty_ids', 'invited_staff_ids', 'invited_student_ids', 'invited_community_ids', 'invited_other_names'])->toArray(),
            [
                'created_by' => auth()->id(), 
                'attachments' => null,
                'entry_code' => Activity::generateEntryCode(),
                'requires_entry_code' => true
            ],
            $pilot
        ));

        if ($activity->isPilot()) {
            $activity->update(['feedback_open_until' => $activity->feedbackWindowEnd()]);
            AuditLog::record('pilot.register', $activity, ['institution' => $institution->code]);
            $this->afterPilotRegistration($activity);
        }

        // Attach participants from database
        $participantMaps = [
            'invited_faculty_ids' => 'faculty',
            'invited_staff_ids' => 'staff',
            'invited_student_ids' => 'student',
            'invited_community_ids' => 'community'
        ];

        foreach ($participantMaps as $key => $type) {
            if (!empty($validated[$key])) {
                foreach ($validated[$key] as $userId) {
                    $activity->participants()->create([
                        'user_id' => $userId,
                        'participant_type' => $type
                    ]);
                }
            }
        }

        // Attach "other" participants (not in database)
        if (!empty($validated['invited_other_names'])) {
            foreach ($validated['invited_other_names'] as $name) {
                $activity->participants()->create([
                    'user_id' => null,
                    'participant_type' => 'other',
                    'name' => $name
                ]);
            }
        }

        return redirect()->route('ceso.activities.show', $activity->id)->with('success', 'Activity created.');
    }

    public function edit(Activity $activity)
    {
        if (auth()->user()->role !== 'CESO') abort(403);

        // Get users for selection and load existing participants
        [$faculty, $staff, $students, $community] = self::participantPickers();

        $activity->load('participants');

        $projects = Project::active()->orderBy('title')->get(['id', 'title']);

        return view('ceso.edit_activity', compact('activity', 'faculty', 'staff', 'students', 'community', 'projects'));
    }

    public function update(Request $request, Activity $activity)
    {
        if (auth()->user()->role !== 'CESO') abort(403);

        // a pilot activity keeps its institution and pilot fields; it cannot move before its registration
        $pilotInstitution = $activity->isPilot() ? $activity->partnerInstitution : null;
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'venue' => 'nullable|string|max:255',
            'start_date' => $activity->isPilot() && $activity->registered_at
                ? 'required|date|after_or_equal:' . $activity->registered_at->toDateString()
                : 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'start_time' => 'nullable',
            'end_time' => 'nullable',
            'conducted_by' => 'nullable|string',
            'fee' => 'nullable|numeric',
            'description' => 'nullable|string',
            ...self::outreachRules($pilotInstitution),
            'invited_faculty_ids' => 'nullable|array',
            'invited_faculty_ids.*' => 'exists:users,id',
            'invited_staff_ids' => 'nullable|array',
            'invited_staff_ids.*' => 'exists:users,id',
            'invited_student_ids' => 'nullable|array',
            'invited_student_ids.*' => 'exists:users,id',
            'invited_community_ids' => 'nullable|array',
            'invited_community_ids.*' => 'exists:users,id',
            'invited_other_names' => 'nullable|array',
            'invited_other_names.*' => 'string|max:255',
        ]);

        $validated['institution_code'] = $validated['institution_code'] ?? null ?: config('ml.institution_code');
        if ($pilotInstitution) {
            $validated['institution_code'] = $pilotInstitution->code;
        }

        // Update activity fields (don't change created_by)
        $activity->update(
            collect($validated)->except(['invited_faculty_ids', 'invited_staff_ids', 'invited_student_ids', 'invited_community_ids', 'invited_other_names'])->toArray()
        );

        if ($activity->isPilot()) {
            $activity->update(['feedback_open_until' => $activity->fresh()->feedbackWindowEnd()]);
            AuditLog::record('pilot.update', $activity, ['fields' => array_keys($activity->getChanges())]);

            return redirect()->route('ceso.activities.show', $activity->id)->with('success', 'Activity updated.');
        }

        // Remove existing participants and re-attach
        $activity->participants()->delete();

        $participantMaps = [
            'invited_faculty_ids' => 'faculty',
            'invited_staff_ids' => 'staff',
            'invited_student_ids' => 'student',
            'invited_community_ids' => 'community'
        ];

        foreach ($participantMaps as $key => $type) {
            if (!empty($validated[$key])) {
                foreach ($validated[$key] as $userId) {
                    $activity->participants()->create([
                        'user_id' => $userId,
                        'participant_type' => $type
                    ]);
                }
            }
        }

        if (!empty($validated['invited_other_names'])) {
            foreach ($validated['invited_other_names'] as $name) {
                $activity->participants()->create([
                    'user_id' => null,
                    'participant_type' => 'other',
                    'name' => $name
                ]);
            }
        }

        return redirect()->route('ceso.activities.show', $activity->id)->with('success', 'Activity updated.');
    }

    public function archive(Activity $activity)
    {
        if (auth()->user()->role !== 'CESO') abort(403);

        $activity->update(['archived_at' => now()]);
        return redirect()->route('ceso.activities.index')->with('success', 'Activity archived successfully.');
    }

    public function restore(Activity $activity)
    {
        if (auth()->user()->role !== 'CESO') abort(403);

        $activity->update(['archived_at' => null]);
        return redirect()->route('ceso.activities.archived')->with('success', 'Activity restored successfully.');
    }

    public function index(Request $request)
    {
        self::authorizeView();

        $query = Activity::whereNull('archived_at');

        // Search functionality
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%$search%")
                  ->orWhere('venue', 'like', "%$search%")
                  ->orWhere('description', 'like', "%$search%");
            });
        }

        // Sorting functionality
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');

        if (in_array($sortBy, ['title', 'venue', 'start_date', 'created_at'])) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $activities = $query->paginate(15, ['*'], 'page', $request->input('page', 1));

        return view('ceso.activities', [
            'activities' => $activities,
            'search' => $request->input('search', ''),
            'sort_by' => $sortBy,
            'sort_order' => $sortOrder,
        ]);
    }

    public function archivedIndex(Request $request)
    {
        self::authorizeView();

        $search = $request->input('search');
        $sort_by = $request->input('sort_by', 'archived_at');
        $sort_order = $request->input('sort_order', 'desc');

        // Validate sort parameters to prevent SQL injection
        $allowed_sorts = ['title', 'venue', 'archived_at', 'start_date'];
        if (!in_array($sort_by, $allowed_sorts)) {
            $sort_by = 'archived_at';
        }
        if (!in_array($sort_order, ['asc', 'desc'])) {
            $sort_order = 'desc';
        }

        $query = Activity::whereNotNull('archived_at');

        if ($search) {
            $query = $query
                ->where('title', 'like', "%$search%")
                ->orWhere('venue', 'like', "%$search%")
                ->orWhere('description', 'like', "%$search%");
        }

        $activities = $query->orderBy($sort_by, $sort_order)->paginate(15)->appends(request()->query());
        return view('ceso.archived_activities', [
            'activities' => $activities,
            'search' => $search,
            'sort_by' => $sort_by,
            'sort_order' => $sort_order
        ]);
    }

    public function show(Activity $activity)
    {
        self::authorizeView();

        // Temporary feedback data
        $feedback = [
            [
                'user' => 'John Doe',
                'role' => 'Student',
                'rating' => 5,
                'comment' => 'The activity was very informative and engaging.'
            ],
            [
                'user' => 'Jane Smith',
                'role' => 'Faculty',
                'rating' => 4,
                'comment' => 'Well-organized but could use more interactive sessions.'
            ],
            [
                'user' => 'Community Member',
                'role' => 'Community',
                'rating' => 5,
                'comment' => 'Great initiative for the community!'
            ]
        ];

        return view('ceso.activity_show', [
            'activity' => $activity,
            'feedback' => $feedback
        ]);
    }

    public function feedback(Request $request, Activity $activity)
    {
        $data = $request->validate([
            'role' => 'nullable|string',
            'source' => 'nullable|string',
            'rating' => 'nullable|integer|min:0|max:5',
            'comment' => 'nullable|string',
            'consent_research' => 'nullable|boolean',
        ]);

        if (!$activity->hasParticipant(auth()->user())) {
            return back()->withErrors(['Only participants can give feedback. Join this activity with the entry code from the organizers first.']);
        }

        $data['user_id'] = auth()->id();
        $data['consent_research'] = $request->boolean('consent_research');
        $data['age_confirmed_18'] = $request->boolean('age_confirmed_18');
        $activity->feedback()->create($data);

        return back()->with('success', 'Thank you for your feedback.');
    }

    public function analyzeFeedback(Activity $activity)
    {
        // IT may open the detail page to see pilot forecasts (§23 A3); the list pages stay CESO/Researcher
        abort_unless(in_array(auth()->user()->role, ['CESO', 'Researcher', 'IT'], true), 403);

        $blinded = Blinding::hides(auth()->user(), $activity);

        // Lexicon-based sentiment stored by the NLP pipeline (php artisan ml:analyze-feedback)
        $feedbackWithRatings = $activity->feedback()->with('sentiment')->get();

        $sentiments = [];
        $sentimentCounts = ['Positive' => 0, 'Neutral' => 0, 'Negative' => 0];
        $ratings = [];

        foreach ($feedbackWithRatings as $fb) {
            if (!$fb->comment || !$fb->sentiment) {
                continue; // no comment, no research consent, or not analysed yet
            }
            $sentiment = ucfirst($fb->sentiment->label);
            $sentiments[] = [
                'comment' => $fb->comment,
                'sentiment' => $sentiment,
                'compound' => $fb->sentiment->compound,
            ];
            $sentimentCounts[$sentiment]++;
        }

        // Collect ratings
        foreach ($feedbackWithRatings as $fb) {
            if ($fb->rating) {
                $ratings[] = $fb->rating;
            }
        }

        // Generate analysis summary
        $totalFeedback = array_sum($sentimentCounts);
        $analysis = $totalFeedback > 0
            ? sprintf(
                'Out of %d feedback comments, %d were positive, %d were neutral, and %d were negative.',
                $totalFeedback,
                $sentimentCounts['Positive'],
                $sentimentCounts['Neutral'],
                $sentimentCounts['Negative']
            )
            : 'No feedback available for sentiment analysis.';

        // Generate decision support insights
        $insights = $this->generateDecisionSupport($activity, $sentimentCounts, $ratings, $feedbackWithRatings);

        // Pass analysis and sentiment counts to the view
        return view('ceso.activity_show', [
            'activity' => $activity,
            'sentiments' => $sentiments,
            'sentimentCounts' => $sentimentCounts,
            'analysis' => $analysis,
            'insights' => $insights,
            'averageRating' => !empty($ratings) ? round(array_sum($ratings) / count($ratings), 2) : null,
            // 4CESO decision support; pilot forecasts/predictions are blinded (§23.1)
            'prediction' => $blinded ? null : $activity->latestPrediction()->with('model.run')->first(),
            'forecast' => $blinded || !$activity->isPilot() ? null : MlForecast::where('activity_id', $activity->id)->with('model')->first(),
            'blinded' => $blinded,
            'finalLabel' => $activity->label,
        ]);
    }

    private function generateDecisionSupport(Activity $activity, $sentimentCounts, $ratings, $feedbackWithRatings)
    {
        $totalFeedback = array_sum($sentimentCounts);
        $insights = [
            'overall_performance' => 'N/A',
            'effectiveness_score' => 0,
            'key_findings' => [],
            'recommendations' => [],
            'sentiment_distribution' => [],
        ];

        if ($totalFeedback === 0) {
            $insights['key_findings'][] = 'No feedback has been collected yet.';
            return $insights;
        }

        // Calculate sentiment percentages
        $positivePercent = round(($sentimentCounts['Positive'] / $totalFeedback) * 100);
        $neutralPercent = round(($sentimentCounts['Neutral'] / $totalFeedback) * 100);
        $negativePercent = round(($sentimentCounts['Negative'] / $totalFeedback) * 100);

        $insights['sentiment_distribution'] = [
            'positive' => $positivePercent,
            'neutral' => $neutralPercent,
            'negative' => $negativePercent,
        ];

        // Calculate effectiveness score (0-100)
        $effectivenessScore = ($sentimentCounts['Positive'] * 100 + $sentimentCounts['Neutral'] * 50) / max($totalFeedback, 1);
        $insights['effectiveness_score'] = round($effectivenessScore);

        // Determine overall performance
        if ($effectivenessScore >= 80) {
            $insights['overall_performance'] = 'Excellent';
        } elseif ($effectivenessScore >= 60) {
            $insights['overall_performance'] = 'Good';
        } elseif ($effectivenessScore >= 40) {
            $insights['overall_performance'] = 'Fair';
        } else {
            $insights['overall_performance'] = 'Needs Improvement';
        }

        // Key findings
        $insights['key_findings'][] = "$positivePercent% of feedback was positive, suggesting good reception.";
        
        if ($negativePercent > 30) {
            $insights['key_findings'][] = "Significant negative feedback ($negativePercent%) indicates areas needing attention.";
        }

        if (!empty($ratings)) {
            $avgRating = array_sum($ratings) / count($ratings);
            $insights['key_findings'][] = "Average rating: " . round($avgRating, 1) . "/5 from " . count($ratings) . " respondents.";
        }

        if ($sentimentCounts['Neutral'] > $sentimentCounts['Positive']) {
            $insights['key_findings'][] = "Many neutral responses suggest mixed or lukewarm reception. Consider clarifying objectives.";
        }

        // Extract common issues from negative feedback
        $negativeComments = $feedbackWithRatings->where('rating', '<=', 2)->pluck('comment')->toArray();
        if (!empty($negativeComments)) {
            $commonIssues = $this->extractCommonThemes($negativeComments);
            if (!empty($commonIssues)) {
                $insights['key_findings'][] = "Common concerns: " . implode(", ", $commonIssues) . ".";
            }
        }

        // Recommendations
        if ($effectivenessScore < 60) {
            $insights['recommendations'][] = "📌 Review activity structure and content delivery to improve participant engagement.";
            $insights['recommendations'][] = "📌 Consider gathering more detailed feedback to understand specific pain points.";
        }

        if ($negativePercent >= 20) {
            $insights['recommendations'][] = "📌 Address key concerns raised in negative feedback before hosting similar activities.";
            $insights['recommendations'][] = "📌 Conduct a post-activity meeting to identify and resolve persistent issues.";
        }

        if ($positivePercent >= 70) {
            $insights['recommendations'][] = "✓ Strong positive feedback indicates successful execution. Replicate this approach in future activities.";
            $insights['recommendations'][] = "✓ Consider using this activity as a model for similar training initiatives.";
        }

        if (empty($ratings) || count($ratings) < ($totalFeedback / 2)) {
            $insights['recommendations'][] = "📌 Encourage more respondents to provide ratings for better quantitative assessment.";
        }

        if ($sentimentCounts['Positive'] > 0 && $sentimentCounts['Negative'] > 0) {
            $insights['recommendations'][] = "📌 Segment feedback by participant type (faculty, students, community) to tailor future improvements.";
        }

        // Add specific improvements based on participant segmentation
        $participantImprovements = $this->generateParticipantSpecificImprovements($feedbackWithRatings);
        if (!empty($participantImprovements)) {
            $insights['participant_improvements'] = $participantImprovements;
        }

        return $insights;
    }

    private function generateParticipantSpecificImprovements($feedbackWithRatings)
    {
        $feedbackByRole = $feedbackWithRatings->groupBy('role');
        $improvements = [];

        foreach ($feedbackByRole as $role => $feedbacks) {
            $lowRatingFeedback = $feedbacks->filter(function ($f) { return $f->rating <= 2; });
            
            if ($lowRatingFeedback->isEmpty()) {
                continue;
            }

            $comments = $lowRatingFeedback->pluck('comment')->toArray();
            $keywords = $this->extractCommonThemes($comments, 5);

            $specificImprovements = [];

            // Faculty-specific improvements
            if ($role === 'Faculty' || $role === 'faculty') {
                $specificImprovements[] = "Increase academic depth or research integration in content";
                $specificImprovements[] = "Provide pre-activity materials or orientation for better preparation";
                $specificImprovements[] = "Allow more time for discussion or Q&A sessions";
                $specificImprovements[] = "Offer continuing education credits or certificates of participation";
            }

            // Student-specific improvements
            elseif ($role === 'Student' || $role === 'student') {
                $specificImprovements[] = "Make content more interactive with group activities or workshops";
                $specificImprovements[] = "Improve venue accessibility (timing, location, transportation)";
                $specificImprovements[] = "Provide practical skills applicable to internships or career";
                $specificImprovements[] = "Offer refreshments or extend break times";
            }

            // Staff-specific improvements
            elseif ($role === 'Staff' || $role === 'staff') {
                $specificImprovements[] = "Better coordinate with departmental schedules to minimize conflicts";
                $specificImprovements[] = "Provide clear communication and expectations beforehand";
                $specificImprovements[] = "Include administrative or operational value in the activity";
                $specificImprovements[] = "Recognize staff contributions or provide incentives";
            }

            // Community-specific improvements
            elseif ($role === 'Community' || $role === 'community') {
                $specificImprovements[] = "Simplify technical jargon for general audience understanding";
                $specificImprovements[] = "Provide transportation assistance or accessible venue";
                $specificImprovements[] = "Offer practical takeaways they can implement immediately";
                $specificImprovements[] = "Include social elements to build community connections";
            }

            if (!empty($specificImprovements) && !empty($keywords)) {
                $improvements[$role] = [
                    'low_rating_count' => $lowRatingFeedback->count(),
                    'total_feedback' => $feedbacks->count(),
                    'common_issues' => $keywords,
                    'specific_improvements' => array_slice($specificImprovements, 0, 3),
                ];
            }
        }

        return $improvements;
    }

    private function extractCommonThemes($comments, $limit = 3)
    {
        $keywords = [];
        $stopWords = ['the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for', 'of', 'is', 'was', 'be', 'were'];

        foreach ($comments as $comment) {
            $words = str_word_count(strtolower($comment), 1);
            foreach ($words as $word) {
                $word = trim($word, '.,!?;:');
                if (strlen($word) > 3 && !in_array($word, $stopWords)) {
                    $keywords[$word] = ($keywords[$word] ?? 0) + 1;
                }
            }
        }

        arsort($keywords);
        return array_slice(array_keys($keywords), 0, $limit);
    }

    public function communityFeedbackForm()
    {
        return view('community.feedback_form');
    }

    public function submitCommunityFeedback(Request $request)
    {
        $validated = $request->validate([
            'activity_id' => 'required|exists:activities,id',
            'role' => 'nullable|string',
            'source' => 'nullable|string',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'required|string|max:1000',
        ]);

        $activity = Activity::findOrFail($validated['activity_id']);
        if (!$activity->hasParticipant(auth()->user())) {
            return back()->withErrors(['Only participants can give feedback. Join this activity with the entry code from the organizers first.']);
        }

        // Check if the user has already submitted feedback for this activity
        $existingFeedback = $activity->feedback()->where('user_id', auth()->id())->first();

        if ($existingFeedback) {
            return back()->withErrors(['You have already submitted feedback for this activity.']);
        }

        // Save feedback (research consent is opt-in)
        ActivityFeedback::create($validated + ['user_id' => auth()->id(), 'consent_research' => $request->boolean('consent_research'),
            'age_confirmed_18' => $request->boolean('age_confirmed_18')]);

        return redirect()->route('community.feedback.form')->with('success', 'Thank you for your feedback!');
    }

    public function explainSentiment(Activity $activity, ActivityFeedback $feedback)
    {
        if (auth()->user()->role !== 'CESO' || $feedback->activity_id !== $activity->id) abort(403);

        $sentiment = $feedback->sentiment;
        if (!$sentiment) {
            $explanation = $feedback->isResearchEligible()
                ? 'This comment has not been analysed yet. IT can run "Analyze feedback" on the ML page.'
                : 'This comment was given without research consent or without confirming age 18+, so it is not analysed.';
        } else {
            $explanation = sprintf(
                'Lexicon-based score (VADER + Filipino lexicon, %s): compound %+.2f. Comments scoring at least +0.05 are positive, at most -0.05 negative, otherwise neutral, so this comment is %s.',
                $sentiment->lexicon_version,
                $sentiment->compound,
                $sentiment->label
            );
        }

        return response()->json([
            'explanation' => $explanation,
        ]);
    }

    /** Activity list and detail pages: CESO, and the Researcher (view only). */
    private static function authorizeView(): void
    {
        abort_unless(in_array(auth()->user()->role, ['CESO', 'Researcher'], true), 403);
    }

    /**
     * Users that can be invited as participants. Partner-institution users never see the host's user
     * directory (CLAUDE.md rule 10); their participants answer the public feedback form instead.
     */
    private static function participantPickers(): array
    {
        if (auth()->user()->isPartner()) {
            return [collect(), collect(), collect(), collect()];
        }

        return [
            User::where('role', 'Faculty')->get(),
            User::where('role', 'IT')->orWhere('role', 'CESO')->whereNull('partner_institution_id')->get(),
            User::where('role', 'Student')->get(),
            User::where('role', 'Community')->get(),
        ];
    }

    /**
     * Validation rules for the 4CESO outreach record fields.
     */
    private static function outreachRules(?PartnerInstitution $pilotInstitution = null): array
    {
        // pilot activities (§23 A2): program, program type, community type, beneficiary group, city, target required;
        // the program must belong to the same partner institution (the exists rule bypasses Eloquent scopes)
        $req = $pilotInstitution ? 'required' : 'nullable';

        return [
            'project_id' => $pilotInstitution
                ? ['required', Rule::exists('projects', 'id')->where('partner_institution_id', $pilotInstitution->id)]
                : 'nullable|exists:projects,id',
            'institution_code' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9-]+$/'],
            'college' => 'nullable|string|max:255',
            'program_type' => [$req, Rule::in(config('ml.program_types'))],
            'partner_community_type' => [$req, Rule::in(config('ml.partner_community_types'))],
            'beneficiary_group' => [$req, Rule::in(config('ml.beneficiary_groups'))],
            'city' => [$req, 'string', 'max:100', 'not_regex:/\d/'],
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
            'target_participants' => $req . '|integer|min:1|max:100000',
            'objectives_achieved' => 'nullable|in:Fully,Partly,Not',
        ];
    }

    /** Same-day registration is allowed only before the start time (the forecast must precede the activity). */
    private static function assertNotStarted(array $validated): void
    {
        $start = Carbon::parse($validated['start_date']);
        if ($start->isToday() && !empty($validated['start_time'])
            && Carbon::parse($validated['start_date'] . ' ' . $validated['start_time'])->lte(now())) {
            throw ValidationException::withMessages([
                'start_time' => 'This activity has already started. Pilot activities must be registered before they take place.',
            ]);
        }
    }

    /** Lock the early forecast right after registration (§23 A3); retried with backoff when Python is down. */
    private function afterPilotRegistration(Activity $activity): void
    {
        CreateForecastJob::dispatch($activity->id);
    }
}
