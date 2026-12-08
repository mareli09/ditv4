<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 4CESO machine-learning decision support
    |--------------------------------------------------------------------------
    |
    | Python (scikit-learn) runs the NLP and ML steps as command-line scripts.
    | Laravel calls them through the Process facade (see App\Services\MlService).
    |
    */

    'python_bin' => env('ML_PYTHON_BIN', 'ml/.venv/bin/python'),

    'path' => env('ML_PATH', 'ml'),

    'timeout' => (int) env('ML_TIMEOUT', 900),

    // §23 B4 sensitivity analysis (5 seeds x 6 conditions): runs from the command line, not the queue
    'sensitivity_timeout' => (int) env('ML_SENSITIVITY_TIMEOUT', 3600),

    // §23 B3 expert validation: holdout profiles per simulated class, and the expert codes on the rating sheets
    'profiles_per_class' => 15,
    'expert_codes' => ['E1', 'E2', 'E3'],

    'institution_code' => env('ML_INSTITUTION_CODE', 'SCH-A'),

    'allow_synthetic' => filter_var(env('ML_ALLOW_SYNTHETIC', false), FILTER_VALIDATE_BOOLEAN),

    'min_labels_per_class' => (int) env('ML_MIN_LABELS_PER_CLASS', 10),

    'enable_xai' => filter_var(env('ML_ENABLE_XAI', true), FILTER_VALIDATE_BOOLEAN),

    // Landing page aggregates from synthetic records (with the synthetic banner). Keep false in production.
    'public_demo_stats' => filter_var(env('ML_PUBLIC_DEMO_STATS', false), FILTER_VALIDATE_BOOLEAN),

    'retention_days' => (int) env('ML_RETENTION_DAYS', 30),

    /*
    | Phase 2 — pilot with partner institutions (CLAUDE.md §23.3)
    | pilot_mode: partner coordinators may register pilot activities, the public QR/link feedback form is open,
    |             and an early forecast is locked at registration. Partner scoping is ALWAYS enforced (rule 10).
    | pilot_blind: hide forecasts/predictions of pilot activities from everyone except Researcher and IT.
    */
    'pilot_mode' => filter_var(env('ML_PILOT_MODE', true), FILTER_VALIDATE_BOOLEAN),

    'pilot_blind' => filter_var(env('ML_PILOT_BLIND', true), FILTER_VALIDATE_BOOLEAN),

    'feedback_window_days' => (int) env('ML_FEEDBACK_WINDOW_DAYS', 14),

    'feedback_rate_limit' => (int) env('ML_FEEDBACK_RATE_LIMIT', 10),

    'pilot_min_activities' => (int) env('ML_PILOT_MIN_ACTIVITIES', 15),

    'annotation_sample' => (int) env('ML_ANNOTATION_SAMPLE', 300),

    // External validation (§23 B1): bootstrap resamples for the 95% CIs (seed 42)
    'pilot_bootstrap' => (int) env('ML_PILOT_BOOTSTRAP', 2000),

    // Pilot protocol deadlines (days after the activity ends)
    'attendance_due_days' => (int) env('ML_ATTENDANCE_DUE_DAYS', 3),

    'rating_due_days' => (int) env('ML_RATING_DUE_DAYS', 7),

    'topics_k' => (int) env('ML_TOPICS_K', 6),

    'seed' => 42,

    'rubric_version' => 'v1',

    'lexicon_version' => 'vader-3.3.2+tl-v2',

    'classes' => ['HIGH', 'MODERATE', 'LOW'],

    'class_names' => [
        'HIGH' => 'High Effectiveness / High Impact',
        'MODERATE' => 'Moderate Effectiveness / Needs Improvement',
        'LOW' => 'Low Effectiveness / Requires Intervention',
    ],

    'algorithms' => [
        'random_forest' => 'Random Forest',
        'svm' => 'Support Vector Machine',
        'naive_bayes' => 'Naïve Bayes',
        'knn' => 'K-Nearest Neighbors',
    ],

    'algorithm_notes' => [
        'random_forest' => 'An ensemble of decision trees that handles many mixed predictors and non-linear relationships, and is robust to noise.',
        'svm' => 'A boundary-based classifier that contrasts with tree methods and works in high-dimensional feature spaces.',
        'naive_bayes' => 'A simple probabilistic baseline that assumes independent features, and is fast and interpretable.',
        'knn' => 'A similarity-based baseline that classifies by the nearest past activities and is sensitive to scaling and irrelevant features.',
    ],

    'program_types' => ['Literacy', 'Health', 'Livelihood', 'Environment', 'Digital Literacy', 'Disaster Preparedness', 'Other'],

    'partner_community_types' => ['Barangay', 'Public School', 'NGO / Foundation', 'Parish', 'LGU Office', 'Other'],

    'beneficiary_groups' => ['Youth', 'Women', 'Senior Citizens', 'Out-of-School Youth', 'Parents', 'Teachers', 'Other'],

    'objectives_achieved' => ['Fully', 'Partly', 'Not'],

    'concern_categories' => ['time', 'venue', 'materials', 'facilitators', 'relevance', 'organization', 'food', 'other'],

    'recommendations' => [
        'time' => 'Review session length and start time',
        'venue' => 'Check venue capacity and ventilation',
        'materials' => 'Prepare materials for 110% of target participants',
        'facilitators' => 'Brief or coach facilitators; use local language',
        'relevance' => 'Validate topic with the partner community before planning',
        'organization' => 'Assign registration and assistance staff',
        'food' => 'Plan meals and refreshments for the full attendance',
        'other' => 'Review the negative comments with the partner community',
    ],

    // Rubric v1 (proposed; must be content-validated by experts before real use).
    'rubric' => [
        'objectives' => [
            'label' => 'Objectives achieved',
            'low' => 'None met',
            'high' => 'All met, with evidence',
        ],
        'outcomes' => [
            'label' => 'Beneficiary outcomes',
            'low' => 'No evidence of benefit',
            'high' => 'Clear documented benefit (skills, outputs, follow-up requests)',
        ],
        'implementation' => [
            'label' => 'Implementation quality',
            'low' => 'Major deviations from plan',
            'high' => 'Delivered as planned (schedule, resources, partners)',
        ],
        'sustainability' => [
            'label' => 'Sustainability',
            'low' => 'No continuation',
            'high' => 'Partner commits to continue / follow-up scheduled',
        ],
    ],

    'disclaimer' => 'Decision support only. Final decisions remain with the CESO Outreach Coordinator and authorized users.',
    'forecast_label' => 'Early forecast — exploratory, low confidence',

    'synthetic_banner' => 'Demonstration results — synthetic data, not real outreach records.',

];
