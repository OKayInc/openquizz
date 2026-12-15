<?php

namespace App\Console\Commands;

use App\Domain\Questions\CatalogueGenerationSchedules;
use Illuminate\Console\Command;

class GenerateDueCatalogueQuestions extends Command
{
    protected $signature = 'trivia:generate-due';

    protected $description = 'Queue due AI catalogue generations within current account and provider limits';

    public function handle(CatalogueGenerationSchedules $schedules): int
    {
        $count = $schedules->dispatchDue();
        $this->info('Queued '.$count.' due catalogue generation request(s).');

        return self::SUCCESS;
    }
}
