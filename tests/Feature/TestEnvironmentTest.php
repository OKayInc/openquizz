<?php

namespace Tests\Feature;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\TestEnvironment;

class TestEnvironmentTest extends TestCase
{
    public function test_cached_config_is_rejected_before_it_is_loaded(): void
    {
        $cache = tempnam(sys_get_temp_dir(), 'trivia-cache-');
        try {
            file_put_contents($cache, '<?php throw new RuntimeException("Loaded unsafe cache");');
            $this->assertRefusal(['APP_CONFIG_CACHE' => $cache], 'cached Laravel configuration');
        } finally {
            unlink($cache);
        }
    }

    public function test_persistent_database_survives_an_attempt_to_run_the_team_rollback_test(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'trivia-db-');
        try {
            (new PDO('sqlite:'.$file))->exec('CREATE TABLE sentinel (id INTEGER)');
            $before = hash_file('sha256', $file);
            $this->assertRefusal(['DB_DATABASE' => $file], 'Refusing to run tests on this database');
            $this->assertSame($before, hash_file('sha256', $file));
        } finally {
            unlink($file);
        }
    }

    private function assertRefusal(array $env, string $message): void
    {
        $process = new Process([
            PHP_BINARY, 'vendor/bin/phpunit', '--do-not-cache-result',
            '--filter', 'test_the_team_migration_can_be_reversed_without_deleting_event_registrations',
            'tests/Feature/TeamMembershipTest.php',
        ], base_path(), $env + [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
        ]);
        $process->run();
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString($message, $process->getOutput().$process->getErrorOutput());
    }

    #[DataProvider('unsafeSettings')]
    public function test_effective_configuration_cannot_redirect_tests(array $settings): void
    {
        config($settings);
        $this->expectException(RuntimeException::class);
        TestEnvironment::verify($this->app);
    }

    public static function unsafeSettings(): array
    {
        return [
            'production' => [['app.env' => 'production']],
            'connection URL' => [['database.connections.sqlite.url' => 'sqlite:///tmp/trivia.sqlite']],
            'write override' => [['database.connections.sqlite.write' => ['database' => 'other']]],
            'network mail' => [['mail.default' => 'smtp']],
            'external queue' => [['queue.default' => 'redis']],
            'MariaDB in the ordinary suite' => [[
                'database.default' => 'mariadb',
                'database.connections.mariadb.database' => 'trivia_test_m3_concurrency',
            ]],
        ];
    }
}
