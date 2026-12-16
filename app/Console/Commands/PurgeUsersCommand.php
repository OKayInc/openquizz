<?php

namespace App\Console\Commands;

use App\Domain\Questions\QuestionMedia;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PurgeUsersCommand extends Command
{
    protected $signature = 'trivia:purge-users {--dry-run : Report affected records without deleting anything}';

    protected $description = 'Permanently purge all users, events, invitations, audit records and sessions';

    // This order works with the original integer schema and the UUID schema.
    private const TABLES = [
        'audit_entries',
        'host_invitations',
        'event_hosts',
        'trivia_events',
        'password_reset_tokens',
        'sessions',
        'users',
    ];

    // Optional tables allow the command to run on an existing pre-M2/M3 installation.
    private const OPTIONAL_TABLES = ['catalogue_review_calls', 'catalogue_generation_calls', 'catalogue_generations', 'catalogue_generation_schedules', 'catalogue_review_requests', 'catalogue_api_activities', 'catalogue_api_tokens', 'catalogue_oauth_refresh_tokens', 'catalogue_oauth_codes', 'catalogue_oauth_grants', 'catalogue_oauth_clients', 'round_exposures', 'event_standings', 'score_entries', 'play_commands', 'play_suggestions', 'play_attempts', 'live_rounds', 'participant_invitations', 'event_deregistrations', 'event_registrations', 'event_teams', 'question_options', 'question_images', 'trivia_questions', 'question_categories', 'catalogue_import_items', 'catalogue_import_batches', 'catalogue_media', 'catalogue_versions', 'catalogue_items'];

    public function handle(): int
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $this->error('Expected M1 table is missing: '.$table);

                return self::FAILURE;
            }
        }

        $tables = [...array_filter(self::OPTIONAL_TABLES, fn (string $table): bool => Schema::hasTable($table)), ...self::TABLES];

        $this->line('Environment: '.app()->environment());
        $this->line('Database: '.DB::connection()->getDatabaseName());
        $this->table(['Table', 'Records'], array_map(
            fn (string $table): array => [$table, DB::table($table)->count()],
            $tables,
        ));

        if ($this->option('dry-run')) {
            $this->info('Dry run: no records were deleted.');

            return self::SUCCESS;
        }

        if (! app()->environment('testing')) {
            if (! app()->isDownForMaintenance()) {
                $this->error('Put this application in maintenance mode with artisan down before purging.');

                return self::FAILURE;
            }

            if (config('session.driver') !== 'database'
                || config('session.table') !== 'sessions'
                || (config('session.connection') ?: DB::getDefaultConnection()) !== DB::getDefaultConnection()
                || config('auth.passwords.users.table') !== 'password_reset_tokens') {
                $this->error('This command requires the standard M1 database session and password reset configuration.');

                return self::FAILURE;
            }
        }

        $this->warn('This includes all system owners, events and questions, not just regular users.');
        $this->warn('Stop workers and back up the database before proceeding.');

        if (! $this->confirm('Permanently delete every listed record?', false)) {
            $this->info('Cancelled. No records were deleted.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($tables): void {
            $paths = [];
            if (Schema::hasTable('question_images')) {
                $paths = DB::table('question_images')->pluck('path')->all();
            }
            if (Schema::hasTable('question_options') && Schema::hasColumn('question_options', 'image_path')) {
                $paths = [...$paths, ...DB::table('question_options')->whereNotNull('image_path')->pluck('image_path')->all()];
            }
            if (Schema::hasTable('catalogue_media')) {
                $paths = [...$paths, ...DB::table('catalogue_media')->pluck('path')->all()];
            }
            if (Schema::hasColumn('catalogue_review_requests', 'graphic_path')) {
                $paths = [...$paths, ...DB::table('catalogue_review_requests')->whereNotNull('graphic_path')->pluck('graphic_path')->all()];
            }
            DB::afterCommit(fn () => QuestionMedia::remove($paths));
            foreach ($tables as $table) {
                DB::table($table)->delete();
            }
        });

        $this->info('All accounts and dependent event records were deleted. Register and verify a new account, then run trivia:make-owner.');

        return self::SUCCESS;
    }
}
