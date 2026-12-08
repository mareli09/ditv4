<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ForgotPasswordController;
use App\Http\Controllers\EmergencyAccessController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\VerifyEmailController;
use App\Http\Controllers\IT\ITDashboardController;
use App\Http\Controllers\IT\ITUserController;
use App\Http\Controllers\CESO\CESOActivityController;
use App\Http\Controllers\CESO\ProjectController;
use App\Http\Controllers\CommunityActivityController;
use App\Http\Controllers\Student\StudentDashboardController;
use App\Http\Controllers\Student\StudentActivityController;
use App\Http\Controllers\Faculty\FacultyDashboardController;
use App\Http\Controllers\Faculty\FacultyActivityController;
use App\Http\Controllers\Staff\StaffDashboardController;
use App\Http\Controllers\Staff\StaffActivityController;
use App\Http\Controllers\WebsiteContentController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\SetupController;


Route::get('/', function () {
    $contents = DB::table('website_contents')->pluck('value', 'key');
    // aggregate counts only: no ML classes or individual comments on public pages
    $publicStats = app(\App\Services\PublicStatsService::class)->get();
    return view('welcome', compact('contents', 'publicStats'));
})->name('home');

Route::post('/contact', function () {
    return back()->with('success', 'Message sent successfully!');
})->name('contact.send');

use App\Http\Controllers\CommunityController;

// Public QR/link feedback form (CLAUDE.md §23 A4): no login, rate-limited submissions, no IP stored.
Route::get('/f/{token}', [\App\Http\Controllers\Pilot\PublicFeedbackController::class, 'show'])
    ->name('public.feedback.show');
Route::post('/f/{token}', [\App\Http\Controllers\Pilot\PublicFeedbackController::class, 'store'])
    ->middleware('throttle:public-feedback')->name('public.feedback.store');

Route::get('/community/register', [CommunityController::class, 'create'])
    ->name('community.register');

Route::post('/community/register', [CommunityController::class, 'store'])
    ->name('community.store');

Route::get('/login', [AuthController::class, 'showLogin'])
    ->name('login');

Route::post('/login', [AuthController::class, 'login'])
    ->name('login.attempt');

Route::post('/logout', [AuthController::class, 'logout'])
    ->name('logout');

// Email verification
Route::middleware(['auth'])->group(function () {
    Route::get('/email/verify', [VerifyEmailController::class, 'notice'])
        ->name('verification.notice');

    Route::post('/email/verify/resend', [VerifyEmailController::class, 'resend'])
        ->name('verification.send');
});

Route::get('/email/verify/{id}/{hash}', [VerifyEmailController::class, 'verify'])
    ->middleware(['signed'])
    ->name('verification.verify');

// Forgot / reset password
Route::get('/forgot-password', [ForgotPasswordController::class, 'showForgotForm'])
    ->name('password.request');

Route::post('/forgot-password', [ForgotPasswordController::class, 'sendResetLink'])
    ->name('password.email');

Route::get('/reset-password/{token}', [ForgotPasswordController::class, 'showResetForm'])
    ->name('password.reset');

Route::post('/reset-password', [ForgotPasswordController::class, 'resetPassword'])
    ->name('password.update');

// Emergency access (break-glass): one-time link to the maintainer in RECOVERY_EMAIL
Route::get('/emergency-access', [EmergencyAccessController::class, 'show'])
    ->name('emergency-access');

Route::post('/emergency-access', [EmergencyAccessController::class, 'send'])
    ->middleware('throttle:3,60')
    ->name('emergency-access.send');

Route::get('/emergency-access/{token}', [EmergencyAccessController::class, 'showReset'])
    ->name('emergency-access.reset');

Route::post('/emergency-access/{token}', [EmergencyAccessController::class, 'reset'])
    ->middleware('throttle:5,60')
    ->name('emergency-access.update');

Route::middleware(['auth'])->group(function () {

    Route::get('/it/dashboard', [ITDashboardController::class, 'index'])
        ->name('it.dashboard');

    Route::prefix('it/users')->name('it.users.')->group(function () {
        Route::get('/', [ITUserController::class, 'index'])->name('index');
        Route::get('/create', [ITUserController::class, 'create'])->name('create');
        Route::post('/', [ITUserController::class, 'store'])->name('store');
        Route::post('import', [ITUserController::class, 'import'])->name('import');
        Route::get('sample-csv', [ITUserController::class, 'sampleCsv'])->name('sample-csv');
        Route::get('/{user}/edit', [ITUserController::class, 'edit'])->name('edit');
        Route::put('/{user}', [ITUserController::class, 'update'])->name('update');
        Route::post('/{user}/activate', [ITUserController::class, 'activate'])->name('activate');
        Route::post('/{user}/deactivate', [ITUserController::class, 'deactivate'])->name('deactivate');
        Route::post('/{user}/restore', [ITUserController::class, 'restore'])->name('restore');
        Route::delete('/{user}', [ITUserController::class, 'destroy'])->name('destroy');
    });

    Route::get('/community/dashboard', [\App\Http\Controllers\Community\CommunityDashboardController::class, 'index'])
        ->name('community.dashboard');
    /*
    Route::get('/community/activities', function() {
        return view('community.activities');
    })->name('community.activities');
    */
    Route::get('/community/activities', [CommunityActivityController::class, 'index'])
        ->name('community.activities');

    Route::get('/community/my-activities', [CommunityActivityController::class, 'myActivities'])
        ->name('community.my-activities');

    Route::get('/community/profile', [ProfileController::class, 'communityShow'])
        ->name('community.profile');

    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])
        ->name('profile.update-password');

    Route::put('/profile', [ProfileController::class, 'updateProfile'])
        ->name('profile.update');

    // personal colour palette (every role)
    Route::put('/profile/theme', [ProfileController::class, 'updateTheme'])
        ->name('profile.theme');

    // IT profile
    Route::get('/it/profile', [ProfileController::class, 'itShow'])
        ->name('it.profile');

    // CESO profile
    Route::get('/ceso/profile', [ProfileController::class, 'cesoShow'])
        ->name('ceso.profile');

    // Student Portal Routes
    Route::get('/student/dashboard', [StudentDashboardController::class, 'index'])
        ->name('student.dashboard');

    Route::get('/student/activities', [StudentActivityController::class, 'index'])
        ->name('student.activities');

    Route::get('/student/my-activities', [StudentActivityController::class, 'myActivities'])
        ->name('student.my-activities');

    Route::get('/student/activities/{activity}', [StudentActivityController::class, 'show'])
        ->name('student.activities.show');

    Route::post('/student/activities/join-with-code', [StudentActivityController::class, 'joinWithCode'])
        ->name('student.activities.join-with-code');

    Route::post('/student/activities/{activity}/feedback', [StudentActivityController::class, 'submitFeedback'])
        ->name('student.activities.feedback');

    Route::get('/student/profile', [ProfileController::class, 'studentShow'])
        ->name('student.profile');

    Route::post('/student/profile/password', [ProfileController::class, 'updatePassword'])
        ->name('student.profile.update-password');

    Route::post('/student/profile', [ProfileController::class, 'updateProfile'])
        ->name('student.profile.update');

    // Faculty Portal Routes
    Route::get('/faculty/dashboard', [FacultyDashboardController::class, 'index'])
        ->name('faculty.dashboard');

    Route::get('/faculty/activities', [FacultyActivityController::class, 'index'])
        ->name('faculty.activities');

    Route::get('/faculty/my-activities', [FacultyActivityController::class, 'myActivities'])
        ->name('faculty.my-activities');

    Route::get('/faculty/activities/{activity}', [FacultyActivityController::class, 'show'])
        ->name('faculty.activities.show');

    Route::post('/faculty/activities/join-with-code', [FacultyActivityController::class, 'joinWithCode'])
        ->name('faculty.activities.join-with-code');

    Route::post('/faculty/activities/{activity}/feedback', [FacultyActivityController::class, 'submitFeedback'])
        ->name('faculty.activities.feedback');

    Route::get('/faculty/profile', [ProfileController::class, 'facultyShow'])
        ->name('faculty.profile');

    Route::post('/faculty/profile/password', [ProfileController::class, 'updatePassword'])
        ->name('faculty.profile.update-password');

    Route::post('/faculty/profile', [ProfileController::class, 'updateProfile'])
        ->name('faculty.profile.update');

    // Staff Portal Routes
    Route::get('/staff/dashboard', [StaffDashboardController::class, 'index'])
        ->name('staff.dashboard');

    Route::get('/staff/activities', [StaffActivityController::class, 'index'])
        ->name('staff.activities');

    Route::get('/staff/my-activities', [StaffActivityController::class, 'myActivities'])
        ->name('staff.my-activities');

    Route::get('/staff/activities/{activity}', [StaffActivityController::class, 'show'])
        ->name('staff.activities.show');

    Route::post('/staff/activities/join-with-code', [StaffActivityController::class, 'joinWithCode'])
        ->name('staff.activities.join-with-code');

    Route::post('/staff/profile/password', [ProfileController::class, 'updatePassword'])
        ->name('staff.profile.update-password');

    Route::post('/staff/profile', [ProfileController::class, 'updateProfile'])
        ->name('staff.profile.update');

    Route::post('/staff/activities/{activity}/feedback', [StaffActivityController::class, 'submitFeedback'])
        ->name('staff.activities.feedback');

    Route::get('/staff/profile', [ProfileController::class, 'staffShow'])
        ->name('staff.profile');

    // CESO staff routes
    Route::get('/ceso/dashboard', [\App\Http\Controllers\CESO\CESODashboardController::class, 'index'])
        ->name('ceso.dashboard');

    // CESO activities
    Route::get('/ceso/activities', [\App\Http\Controllers\CESO\CESOActivityController::class, 'index'])
        ->name('ceso.activities.index');

    Route::get('/ceso/activities/create', [\App\Http\Controllers\CESO\CESOActivityController::class, 'create'])
        ->name('ceso.activities.create');

    Route::post('/ceso/activities', [\App\Http\Controllers\CESO\CESOActivityController::class, 'store'])
        ->name('ceso.activities.store');

    Route::get('/ceso/activities/archived', [\App\Http\Controllers\CESO\CESOActivityController::class, 'archivedIndex'])
        ->name('ceso.activities.archived');

    Route::get('/ceso/activities/{activity}', [\App\Http\Controllers\CESO\CESOActivityController::class, 'analyzeFeedback'])
        ->name('ceso.activities.show');

    Route::get('/ceso/activities/{activity}/edit', [\App\Http\Controllers\CESO\CESOActivityController::class, 'edit'])
        ->name('ceso.activities.edit');

    Route::put('/ceso/activities/{activity}', [\App\Http\Controllers\CESO\CESOActivityController::class, 'update'])
        ->name('ceso.activities.update');

    Route::post('/ceso/activities/{activity}/archive', [\App\Http\Controllers\CESO\CESOActivityController::class, 'archive'])
        ->name('ceso.activities.archive');

    Route::post('/ceso/activities/{activity}/restore', [\App\Http\Controllers\CESO\CESOActivityController::class, 'restore'])
        ->name('ceso.activities.restore');

    Route::post('/ceso/activities/{activity}/feedback', [\App\Http\Controllers\CESO\CESOActivityController::class, 'feedback'])
        ->name('ceso.activities.feedback');

    Route::get('/ceso/activities/{activity}/analyze', [\App\Http\Controllers\CESO\CESOActivityController::class, 'analyzeFeedback'])
        ->name('ceso.activities.analyze');

    // Pilot activity tools (CLAUDE.md §23 A4-A6). CESO incl. partner coordinators (the Activity scope isolates them).
    Route::middleware('role:CESO')->group(function () {
        Route::get('/ceso/activities/{activity}/qr', [\App\Http\Controllers\CESO\PilotActivityController::class, 'qr'])
            ->name('ceso.activities.qr');
        Route::get('/ceso/activities/{activity}/paper-feedback', [\App\Http\Controllers\CESO\PilotActivityController::class, 'paperForm'])
            ->name('ceso.activities.paper-feedback');
        Route::post('/ceso/activities/{activity}/paper-feedback', [\App\Http\Controllers\CESO\PilotActivityController::class, 'paperStore'])
            ->name('ceso.activities.paper-feedback.store');
        Route::post('/ceso/activities/{activity}/attendance', [\App\Http\Controllers\CESO\PilotActivityController::class, 'attendance'])
            ->name('ceso.activities.attendance');
    });

    // CESO projects (outreach programs). CESO only; partner coordinators see their own institution's programs.
    Route::middleware('role:CESO')->group(function () {
    Route::get('/ceso/projects', [\App\Http\Controllers\CESO\ProjectController::class, 'index'])
        ->name('ceso.projects.index');

    Route::get('/ceso/projects/create', [\App\Http\Controllers\CESO\ProjectController::class, 'create'])
        ->name('ceso.projects.create');

    Route::post('/ceso/projects', [\App\Http\Controllers\CESO\ProjectController::class, 'store'])
        ->name('ceso.projects.store');

    Route::get('/ceso/projects/archived', [\App\Http\Controllers\CESO\ProjectController::class, 'archivedIndex'])
        ->name('ceso.projects.archived');

    Route::get('/ceso/projects/{project}', [\App\Http\Controllers\CESO\ProjectController::class, 'show'])
        ->name('ceso.projects.show');

    Route::get('/ceso/projects/{project}/edit', [\App\Http\Controllers\CESO\ProjectController::class, 'edit'])
        ->name('ceso.projects.edit');

    Route::put('/ceso/projects/{project}', [\App\Http\Controllers\CESO\ProjectController::class, 'update'])
        ->name('ceso.projects.update');

    Route::post('/ceso/projects/{project}/archive', [\App\Http\Controllers\CESO\ProjectController::class, 'archive'])
        ->name('ceso.projects.archive');

    Route::post('/ceso/projects/{project}/restore', [\App\Http\Controllers\CESO\ProjectController::class, 'restore'])
        ->name('ceso.projects.restore');
    });


    // Community feedback route
    Route::get('/community/feedback', [CESOActivityController::class, 'communityFeedbackForm'])->name('community.feedback.form');
    Route::post('/community/feedback', [CESOActivityController::class, 'submitCommunityFeedback'])->name('community.feedback.submit');

    // Community joining activities
    Route::post('/community/activities/join-with-code', [CommunityActivityController::class, 'joinWithCode'])->name('community.activities.join-with-code');

    // Community submitting feedback
    Route::post('/community/activities/{activity}/feedback', [CommunityActivityController::class, 'submitFeedback'])->name('community.activities.feedback');

    // Community viewing activity details
    Route::get('/community/activities/{activity}', [CommunityActivityController::class, 'show'])->name('community.activities.show');

    // Route for sentiment explanation
    Route::post('/activities/{activity}/feedback/{feedback}/explain', [CESOActivityController::class, 'explainSentiment'])->name('ceso.activities.feedback.explain');

    // Route for community's joined activities
    Route::get('/community/my-activities', [CommunityActivityController::class, 'myActivities'])->name('community.my-activities');

    // Website CMS and announcements: host CESO only (never partner-institution users)
    Route::middleware(['host', 'role:CESO'])->group(function () {
    // Website Content Management
    Route::get('/ceso/website',[WebsiteContentController::class, 'index'])
        ->name('ceso.website.index');

    Route::put('/ceso/website', [WebsiteContentController::class, 'update'])
        ->name('ceso.website.update');
    Route::put('/ceso/website/hero', [WebsiteContentController::class, 'updateHero'])->name('ceso.website.hero.update');
    Route::put('/ceso/website/about', [WebsiteContentController::class, 'updateAbout'])->name('ceso.website.about.update');
    Route::put('/ceso/website/news', [WebsiteContentController::class, 'updateNews'])->name('ceso.website.news.update');
    Route::put('/ceso/website/cta', [WebsiteContentController::class, 'updateCTA'])->name('ceso.website.cta.update');
    Route::put('/ceso/website/contact', [WebsiteContentController::class, 'updateContact'])->name('ceso.website.contact.update');
    Route::put('/ceso/website/footer', [WebsiteContentController::class, 'updateFooter'])->name('ceso.website.footer.update');
    Route::put('/ceso/website/theme', [WebsiteContentController::class, 'updateTheme'])->middleware('role:CESO')->name('ceso.website.theme.update');

    // CESO announcements
    Route::get('/ceso/announcements', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'index'])
        ->name('ceso.announcements.index');

    Route::get('/ceso/announcements/create', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'create'])
        ->name('ceso.announcements.create');

    Route::post('/ceso/announcements', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'store'])
        ->name('ceso.announcements.store');

    Route::get('/ceso/announcements/{announcement}', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'show'])
        ->name('ceso.announcements.show');

    Route::get('/ceso/announcements/{announcement}/edit', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'edit'])
        ->name('ceso.announcements.edit');

    Route::put('/ceso/announcements/{announcement}', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'update'])
        ->name('ceso.announcements.update');

    Route::post('/ceso/announcements/{announcement}/archive', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'archive'])
        ->name('ceso.announcements.archive');

    Route::post('/ceso/announcements/{announcement}/restore', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'restore'])
        ->name('ceso.announcements.restore');

    Route::delete('/ceso/announcements/{announcement}', [\App\Http\Controllers\CESO\CESOAnnouncementController::class, 'destroy'])
        ->name('ceso.announcements.destroy');
    });

    Route::middleware('role:IT')->get('/create-test-table', function () {
        \Illuminate\Support\Facades\DB::statement('CREATE TABLE IF NOT EXISTS website_contents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            `key` VARCHAR(255) UNIQUE,
            `value` TEXT,
            carousel_images JSON,
            about_description TEXT,
            mission TEXT,
            vision TEXT,
            created_at TIMESTAMP NULL DEFAULT NULL,
            updated_at TIMESTAMP NULL DEFAULT NULL
        );');

        return 'Test table created successfully.';
    });
});

// ------------------------------------------------------------------
// 4CESO machine-learning decision support
// ------------------------------------------------------------------
// Pilot tracker (§23 A8): Researcher + host IT see all institutions; partner coordinators their own row only
Route::middleware(['auth', 'role:Researcher,IT,CESO'])->group(function () {
    Route::get('/research/pilot', [\App\Http\Controllers\Research\PilotTrackerController::class, 'index'])
        ->name('research.pilot');
});

// ------------------------------------------------------------------
// Validation and analysis (§23 Part B): Researcher + host IT
Route::middleware(['auth', 'host', 'role:Researcher,IT'])->prefix('research')->name('research.')->group(function () {
    Route::get('/profiles', [\App\Http\Controllers\Research\ExpertProfileController::class, 'index'])->name('profiles');
    Route::post('/profiles', [\App\Http\Controllers\Research\ExpertProfileController::class, 'make'])->name('profiles.make');
    Route::get('/profiles/cards', [\App\Http\Controllers\Research\ExpertProfileController::class, 'cards'])->name('profiles.cards');
    Route::get('/profiles/sheet', [\App\Http\Controllers\Research\ExpertProfileController::class, 'sheet'])->name('profiles.sheet');
    Route::post('/profiles/import', [\App\Http\Controllers\Research\ExpertProfileController::class, 'import'])->name('profiles.import');
    Route::get('/profiles/report', [\App\Http\Controllers\Research\ExpertProfileController::class, 'report'])->name('profiles.report');

    // B5 validation export bundle (ZIP + SHA-256 manifest)
    Route::post('/pilot/bundle', [\App\Http\Controllers\Research\PilotTrackerController::class, 'bundle'])->name('pilot.bundle');

    // B1 external validation on the pilot
    Route::get('/pilot/validation', [\App\Http\Controllers\Research\PilotValidationController::class, 'index'])->name('pilot.validation');
    Route::post('/pilot/validation', [\App\Http\Controllers\Research\PilotValidationController::class, 'run'])->name('pilot.validation.run');
    Route::get('/pilot/validation/download', [\App\Http\Controllers\Research\PilotValidationController::class, 'download'])->name('pilot.validation.download');

    // B2 sentiment annotation: sets, consensus and report
    Route::get('/annotation', [\App\Http\Controllers\Research\AnnotationController::class, 'index'])->name('annotation');
    Route::post('/annotation', [\App\Http\Controllers\Research\AnnotationController::class, 'store'])->name('annotation.store');
    Route::post('/annotation/{set}/close', [\App\Http\Controllers\Research\AnnotationController::class, 'close'])->name('annotation.close');
    Route::get('/annotation/{set}/consensus', [\App\Http\Controllers\Research\AnnotationController::class, 'consensus'])->name('annotation.consensus');
    Route::post('/annotation/{set}/items/{item}/consensus', [\App\Http\Controllers\Research\AnnotationController::class, 'storeConsensus'])->name('annotation.consensus.store');
    Route::get('/annotation/{set}/download', [\App\Http\Controllers\Research\AnnotationController::class, 'download'])->name('annotation.download');
});

// B2 annotators: the two host CESO/Researcher accounts assigned to a set (checked in the controller)
Route::middleware(['auth', 'host', 'role:CESO,Researcher'])->prefix('research')->name('research.')->group(function () {
    Route::get('/annotate', [\App\Http\Controllers\Research\AnnotationController::class, 'assigned'])->name('annotation.assigned');
    Route::get('/annotation/{set}/label', [\App\Http\Controllers\Research\AnnotationController::class, 'label'])->name('annotation.label');
    Route::post('/annotation/{set}/label/{item}', [\App\Http\Controllers\Research\AnnotationController::class, 'storeLabel'])->name('annotation.label.store');
});

// ------------------------------------------------------------------
// ML results: host users only (partner-institution users never see ML pages, §23.1); Researcher views
Route::middleware(['auth', 'host', 'role:CESO,IT,Researcher'])->group(function () {
    Route::get('/ceso/ml', [\App\Http\Controllers\CESO\MlDashboardController::class, 'index'])
        ->name('ceso.ml.index');
    Route::get('/ceso/ml/runs/{run}/download', [\App\Http\Controllers\CESO\MlDashboardController::class, 'download'])
        ->name('ceso.ml.download');
    Route::get('/ceso/ml/sensitivity/download', [\App\Http\Controllers\CESO\MlDashboardController::class, 'sensitivityDownload'])
        ->name('ceso.ml.sensitivity.download');
});

Route::middleware(['auth', 'host', 'role:CESO,Researcher'])->group(function () {
    Route::get('/ceso/ml/predictions', [\App\Http\Controllers\CESO\MlDashboardController::class, 'predictions'])
        ->name('ceso.ml.predictions');
    Route::get('/ceso/feedback-analysis', [\App\Http\Controllers\CESO\FeedbackAnalysisController::class, 'index'])
        ->name('ceso.feedback-analysis');
});

Route::middleware(['auth', 'host', 'role:CESO'])->group(function () {
    Route::post('/ceso/ml/predict', [\App\Http\Controllers\CESO\MlDashboardController::class, 'predict'])
        ->name('ceso.ml.predict');
    Route::put('/ceso/nlp-topics/{topic}', [\App\Http\Controllers\CESO\FeedbackAnalysisController::class, 'updateTopic'])
        ->name('ceso.nlp-topics.update');
    Route::post('/ceso/sentiment-validation', [\App\Http\Controllers\CESO\FeedbackAnalysisController::class, 'validateSentiment'])
        ->name('ceso.sentiment-validation.store');
});

// Labeling: host CESO and partner raters (the Activity scope limits partners to their institution)
Route::middleware(['auth', 'role:CESO'])->group(function () {
    Route::get('/ceso/labeling',[\App\Http\Controllers\CESO\LabelingController::class, 'index'])
        ->name('ceso.labeling.index');
    Route::get('/ceso/labeling/{activity}', [\App\Http\Controllers\CESO\LabelingController::class, 'show'])
        ->name('ceso.labeling.show');
    Route::post('/ceso/labeling/{activity}', [\App\Http\Controllers\CESO\LabelingController::class, 'store'])
        ->name('ceso.labeling.store');
    Route::post('/ceso/labeling/{activity}/consensus', [\App\Http\Controllers\CESO\LabelingController::class, 'consensus'])
        ->name('ceso.labeling.consensus');
});

Route::middleware(['auth', 'host', 'role:IT'])->prefix('it/ml')->name('it.ml.')->group(function () {
    Route::get('/', [\App\Http\Controllers\IT\ITMlController::class, 'index'])->name('index');
    Route::post('/import', [\App\Http\Controllers\IT\ITMlController::class, 'import'])->name('import');
    Route::post('/import/{token}/commit', [\App\Http\Controllers\IT\ITMlController::class, 'importCommit'])->name('import.commit');
    Route::post('/synthetic', [\App\Http\Controllers\IT\ITMlController::class, 'loadSynthetic'])->name('synthetic.load');
    Route::delete('/synthetic', [\App\Http\Controllers\IT\ITMlController::class, 'purgeSynthetic'])->name('synthetic.purge');
    Route::post('/analyze-feedback', [\App\Http\Controllers\IT\ITMlController::class, 'analyzeFeedback'])->name('analyze');
    Route::post('/train', [\App\Http\Controllers\IT\ITMlController::class, 'train'])->name('train');
    Route::get('/runs/{run}/status', [\App\Http\Controllers\IT\ITMlController::class, 'status'])->name('runs.status');
    Route::delete('/runs/{run}', [\App\Http\Controllers\IT\ITMlController::class, 'destroyRun'])->name('runs.destroy');
    Route::post('/models/{model}/activate', [\App\Http\Controllers\IT\ITMlController::class, 'activate'])->name('models.activate');
    Route::get('/health', [\App\Http\Controllers\IT\ITMlController::class, 'health'])->name('health');
});

// Phase 2 (§23 A1): partner institutions and their coordinator/rater accounts
Route::middleware(['auth', 'host', 'role:IT'])->prefix('it/partners')->name('it.partners.')->group(function () {
    Route::get('/', [\App\Http\Controllers\IT\ITPartnerController::class, 'index'])->name('index');
    Route::post('/', [\App\Http\Controllers\IT\ITPartnerController::class, 'storeInstitution'])->name('store');
    Route::put('/{institution}', [\App\Http\Controllers\IT\ITPartnerController::class, 'updateInstitution'])->name('update');
    Route::post('/{institution}/accounts', [\App\Http\Controllers\IT\ITPartnerController::class, 'storeAccount'])->name('accounts.store');
    Route::post('/accounts/{user}/deactivate', [\App\Http\Controllers\IT\ITPartnerController::class, 'deactivateAccount'])->name('accounts.deactivate');
    Route::post('/accounts/{user}/activate', [\App\Http\Controllers\IT\ITPartnerController::class, 'activateAccount'])->name('accounts.activate');
});

// Database setup routes
// (schema maintenance: IT only)
Route::middleware(['auth', 'role:IT'])->group(function () {
    Route::get('/setup', [SetupController::class, 'index'])->name('setup.index');
    Route::post('/setup/add-entry-codes', [SetupController::class, 'addEntryCodeColumn'])->name('setup.add-entry-codes');
});

// Public announcements routes
Route::get('/announcements', [AnnouncementController::class, 'index'])
    ->name('announcements.index');

Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])
    ->name('announcements.show');