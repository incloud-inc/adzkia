<?php

namespace Tests;

use App\Models\Scopes\TenantScope;
use App\Services\ExamGradingService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function tearDown(): void
    {
        ExamGradingService::clearMemoryCache();
        TenantScope::clearCache();
        parent::tearDown();
    }
}
