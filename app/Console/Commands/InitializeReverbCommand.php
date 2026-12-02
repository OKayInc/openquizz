<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class InitializeReverbCommand extends Command
{
    protected $signature = 'trivia:reverb-init';

    protected $description = 'Fill missing Reverb credentials in .env without changing existing values';

    public function handle(): int
    {
        $path = app()->environmentFilePath();
        if (! File::exists($path)) {
            $this->error('Copy .env.example to .env first.');

            return self::FAILURE;
        }
        $original = File::get($path);
        $contents = $original;
        foreach (['REVERB_APP_ID' => 'trivia-'.Str::random(12), 'REVERB_APP_KEY' => Str::random(32), 'REVERB_APP_SECRET' => Str::random(64)] as $key => $value) {
            $pattern = '/^'.preg_quote($key, '/').'=(.*)$/m';
            if (preg_match($pattern, $contents, $match)) {
                if (trim($match[1], " \t\r\n\"'") !== '') {
                    continue;
                }
                $contents = preg_replace($pattern, $key.'='.$value, $contents);
            } else {
                $contents = rtrim($contents).PHP_EOL.$key.'='.$value.PHP_EOL;
            }
        }
        if ($contents !== $original) {
            File::replace($path, $contents);
            chmod($path, 0600);
        }
        $this->info('Reverb credentials are configured. Existing values were preserved.');
        $this->line('Run php artisan config:clear and restart Reverb / queue workers after configuration changes.');

        return self::SUCCESS;
    }
}
