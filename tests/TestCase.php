<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function userWithRole(string $role, array $attributes = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => 1] + $attributes);
    }
}
