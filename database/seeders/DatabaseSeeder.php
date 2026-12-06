<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(WebsiteContentSeeder::class);
        $this->call(ActivitySeeder::class);
        $this->call(AnnouncementSeeder::class);

        // Create test users
        User::updateOrCreate(
            ['email' => 'itadmin@test.com'],
            [
                'name' => 'IT Administrator',
                'password' => bcrypt('password123'),
                'role' => 'IT',
                'is_active' => 1,
            ]
        );

        User::updateOrCreate(
            ['email' => 'community@test.com'],
            [
                'name' => 'Community User',
                'password' => bcrypt('password1234'),
                'role' => 'Community',
                'is_active' => 1,
                'first_name' => 'Sample',
                'last_name' => 'Community',
                'phone' => '09123456789',
                'address' => 'Sample Address',
                'barangay' => 'Sample Barangay'
            ]
        );

        User::updateOrCreate(
            ['email' => 'ceso@test.com'],
            [
                'name' => 'CESO Staff',
                'password' => bcrypt('cesoPass123'),
                'role' => 'CESO',
                'is_active' => 1
            ]
        );

        User::updateOrCreate(
            ['email' => 'student@test.com'],
            [
                'name' => 'Sample Student',
                'password' => bcrypt('student123'),
                'role' => 'Student',
                'is_active' => 1,
                'first_name' => 'Sample',
                'last_name' => 'Student',
                'phone' => '09998765432',
                'address' => 'Student Address',
                'barangay' => 'Student Barangay'
            ]
        );

        User::updateOrCreate(
            ['email' => 'faculty@test.com'],
            [
                'name' => 'Sample Faculty',
                'password' => bcrypt('faculty123'),
                'role' => 'Faculty',
                'is_active' => 1,
                'first_name' => 'Sample',
                'last_name' => 'Faculty',
                'phone' => '09876543210',
                'address' => 'Faculty Address',
                'barangay' => 'Faculty Barangay'
            ]
        );

        User::updateOrCreate(
            ['email' => 'staff@test.com'],
            [
                'name' => 'Sample Staff',
                'password' => bcrypt('staff123'),
                'role' => 'Staff',
                'is_active' => 1,
                'first_name' => 'Sample',
                'last_name' => 'Staff',
                'phone' => '09987654321',
                'address' => 'Staff Address',
                'barangay' => 'Staff Barangay'
            ]
        );

        // Create 10 registered community users for projects and activities
        $registeredUsers = [];
        for ($i = 1; $i <= 10; $i++) {
            $user = User::firstOrCreate(
                ['email' => "registereduser{$i}@test.com"],
                [
                    'name' => "Registered User {$i}",
                    'password' => bcrypt('password123'),
                    'role' => 'Community',
                    'is_active' => 1,
                    'first_name' => "User",
                    'last_name' => "Number {$i}",
                    'phone' => "091234567" . str_pad($i, 2, '0', STR_PAD_LEFT),
                    'address' => "Sample Address {$i}",
                    'barangay' => "Sample Barangay {$i}"
                ]
            );
            $registeredUsers[] = $user;
        }

        // Phase 2: Researcher (views everything CESO and IT can view, pilot reports; cannot activate models)
        User::updateOrCreate(
            ['email' => 'researcher@test.com'],
            [
                'name' => 'Researcher',
                'password' => bcrypt('researcher123'),
                'role' => 'Researcher',
                'is_active' => 1,
            ]
        );

        // Phase 2: pilot partner institutions PHEI-1..3 (placeholder names)
        $this->call(PartnerInstitutionSeeder::class);

        // Seeded demo accounts count as verified, so a fresh install without mail can still log in
        User::where('email', 'like', '%@test.com')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => now()]);

        // Now call ProjectSeeder after users are created
        $this->call(ProjectSeeder::class);

        // 4CESO synthetic demonstration data (only when ML_ALLOW_SYNTHETIC=true)
        if (config('ml.allow_synthetic')) {
            $this->call(SyntheticOutreachSeeder::class);
        }

        // Fetch all users
        $users = \App\Models\User::take(15)->get();

        // Add dummy feedback and participants for testing
        $activity = \App\Models\Activity::first(); // Use the first activity for testing

        if ($activity && $users->isNotEmpty()) {
            $feedbackData = [
                ['comment' => 'The activity was very informative and engaging.', 'rating' => 5, 'role' => 'Student'],
                ['comment' => 'Well-organized but could use more interactive sessions.', 'rating' => 4, 'role' => 'Faculty'],
                ['comment' => 'Great initiative for the community!', 'rating' => 5, 'role' => 'Community'],
                ['comment' => 'It was okay, but I expected more.', 'rating' => 3, 'role' => 'Student'],
                ['comment' => 'Not very engaging.', 'rating' => 2, 'role' => 'Faculty'],
                ['comment' => 'Excellent event! Very well planned.', 'rating' => 5, 'role' => 'Community'],
                ['comment' => 'Could have been better.', 'rating' => 3, 'role' => 'Student'],
                ['comment' => 'Loved the interactive sessions.', 'rating' => 4, 'role' => 'Faculty'],
                ['comment' => 'A bit too long, but informative.', 'rating' => 3, 'role' => 'Community'],
                ['comment' => 'Fantastic experience!', 'rating' => 5, 'role' => 'Student'],
                ['comment' => 'The venue was not great.', 'rating' => 2, 'role' => 'Faculty'],
                ['comment' => 'Very inspiring!', 'rating' => 5, 'role' => 'Community'],
                ['comment' => 'Average event.', 'rating' => 3, 'role' => 'Student'],
                ['comment' => 'Good effort, but needs improvement.', 'rating' => 3, 'role' => 'Faculty'],
                ['comment' => 'Highly recommended!', 'rating' => 5, 'role' => 'Community'],
            ];

            foreach ($feedbackData as $index => $feedback) {
                $activity->feedback()->create([
                    'user_id' => $users[$index % $users->count()]->id, // Rotate through users
                    'role' => $feedback['role'],
                    'comment' => $feedback['comment'],
                    'rating' => $feedback['rating'],
                ]);
            }

            // Add some registered users as participants to the activity
            foreach ($registeredUsers as $user) {
                if (!$activity->participants()->where('user_id', $user->id)->exists()) {
                    $activity->participants()->create([
                        'user_id' => $user->id,
                        'participant_type' => 'community',
                    ]);
                }
            }
        }
}
}