<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class UuidMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_conversion_refuses_to_drop_nonempty_tables(): void
    {
        $user = User::factory()->create();
        $migration = require database_path('migrations/2026_12_03_220000_use_uuid_primary_keys.php');

        try {
            $migration->up();
            $this->fail('Expected a nonempty schema to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('requires empty M1', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }
}
