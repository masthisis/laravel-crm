<?php

namespace Tests;

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The panel theme is a Vite build; tests (and CI) run without compiled assets.
        $this->withoutVite();

        // Reference data (lead types, code lists) is seeded, never hard-coded: every DB test gets it.
        if (in_array(RefreshDatabase::class, class_uses_recursive($this), true)) {
            $this->seed(ReferenceDataSeeder::class);
        }
    }
}
