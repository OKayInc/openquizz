<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class InitializeReverbTest extends TestCase
{
    public function test_initialization_fills_missing_credentials_and_preserves_existing_secrets(): void
    {
        $directory = sys_get_temp_dir().'/trivia-env-'.Str::uuid();
        File::makeDirectory($directory);
        $this->app->useEnvironmentPath($directory);
        File::put($directory.'/.env', "APP_KEY=keep-application-key\nREVERB_APP_ID=existing-id\nREVERB_APP_KEY=\nREVERB_APP_SECRET=\n");

        try {
            $this->artisan('trivia:reverb-init')->assertSuccessful();
            $first = File::get($directory.'/.env');
            $this->assertStringContainsString('APP_KEY=keep-application-key', $first);
            $this->assertStringContainsString('REVERB_APP_ID=existing-id', $first);
            $this->assertMatchesRegularExpression('/REVERB_APP_KEY=[A-Za-z0-9]{32}\n/', $first);
            $this->assertMatchesRegularExpression('/REVERB_APP_SECRET=[A-Za-z0-9]{64}\n/', $first);
            $this->artisan('trivia:reverb-init')->assertSuccessful();
            $this->assertSame($first, File::get($directory.'/.env'));
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
