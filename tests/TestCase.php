<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function createTestTenant(
        int $tenantId = 1,
        bool $active = true
    ): void {
        DB::table('tenants')->updateOrInsert(
            ['tenant_id' => $tenantId],
            [
                'name' => 'Test Tenant ' . $tenantId,
                'domain' => 'tenant-' . $tenantId . '.test',
                'is_active' => $active,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
}
