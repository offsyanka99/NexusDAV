<?php

namespace Tests;

use App\Listeners\DispatchScheduledTasks;
use App\Services\Dav\FileStorage;
use App\Services\Scheduling\ScheduledTasks;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The test jobs do not build the front-end assets (the portal theme).
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        ScheduledTasks::forgetRegistered();
        DispatchScheduledTasks::reset();
        FileStorage::forgetFreeSpace();

        parent::tearDown();
    }
}
