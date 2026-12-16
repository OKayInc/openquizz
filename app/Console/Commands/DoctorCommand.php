<?php

namespace App\Console\Commands;

use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueProviderSetting;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DoctorCommand extends Command
{
    protected $signature = 'trivia:doctor';

    protected $description = 'Check database, M2 media storage, Redis and Reverb configuration';

    public function handle(): int
    {
        $failed = false;
        $check = function (string $name, Closure $probe) use (&$failed): void {
            try {
                $probe();
                $this->info('[PASS] '.$name);
            } catch (Throwable $error) {
                $failed = true;
                $this->error('[FAIL] '.$name.' ('.$error::class.')');
            }
        };
        $check('Database and migrations', function (): void {
            DB::select('select 1');
            foreach (['users', 'trivia_events', 'event_hosts', 'failed_jobs', 'sessions', 'host_invitations', 'audit_entries', 'question_categories', 'trivia_questions', 'question_options', 'question_images', 'event_registrations', 'event_deregistrations'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException('Missing migration.');
                }
            }
        });
        $check('M2 schema', function (): void {
            $columns = [
                'trivia_events' => ['description', 'scheduled_at', 'visibility', 'payment_required', 'password_hash', 'participation_mode', 'answer_mode', 'correct_points', 'incorrect_penalty', 'question_time_limit_seconds', 'admission_price_minor', 'admission_currency', 'published_at'],
                'trivia_questions' => ['id', 'trivia_event_id', 'question_category_id', 'prompt', 'answer_type', 'exact_answer', 'position', 'correct_points', 'incorrect_penalty', 'time_limit_seconds'],
                'question_categories' => ['id', 'trivia_event_id', 'name', 'name_key'],
                'question_options' => ['id', 'trivia_question_id', 'label', 'is_correct', 'position', 'image_path', 'image_mime', 'image_size_bytes', 'image_sha256'],
                'question_images' => ['id', 'trivia_question_id', 'path', 'mime', 'size_bytes', 'sha256', 'position'],
            ];
            foreach ($columns as $table => $required) {
                if (! Schema::hasColumns($table, $required)) {
                    throw new RuntimeException('Missing M2 migration.');
                }
            }
        });
        $check('M3 registration schema', function (): void {
            if (! Schema::hasColumn('trivia_events', 'timezone') || ! Schema::hasColumn('users', 'timezone')) {
                throw new RuntimeException('Missing time zone migration.');
            }
            if (! Schema::hasColumns('event_registrations', ['id', 'trivia_event_id', 'user_id', 'event_team_id', 'checked_in_at', 'checked_in_by', 'created_at', 'updated_at'])) {
                throw new RuntimeException('Missing M3 migration.');
            }
            if (! Schema::hasColumns('event_teams', ['id', 'trivia_event_id', 'name', 'name_key', 'created_by', 'join_token'])
                || ! Schema::hasColumn('trivia_events', 'check_in_open')) {
                throw new RuntimeException('Missing teams and check-in migration.');
            }
            if (! Schema::hasColumns('participant_invitations', ['id', 'trivia_event_id', 'email', 'invited_by', 'status', 'expires_at'])) {
                throw new RuntimeException('Missing participant invitation migration.');
            }
            if (! Schema::hasColumns('trivia_events', ['refund_policy', 'refund_terms'])
                || ! Schema::hasColumns('event_deregistrations', ['id', 'registration_id', 'trivia_event_id', 'user_id', 'removed_by', 'removal_kind', 'refund_policy', 'refund_terms', 'refund_basis_points', 'event_scheduled_at', 'refund_status', 'created_at', 'updated_at'])) {
                throw new RuntimeException('Missing deregistration and refund policy migration.');
            }
        });
        $check('M5 gameplay schema', function (): void {
            if (! Schema::hasColumns('trivia_events', ['scoring_mode', 'team_answer_mode', 'allow_ties', 'speaking_seconds'])
                || ! Schema::hasColumns('trivia_questions', ['answer_mode', 'buzzer_delivery', 'alternative_answers', 'is_tiebreaker'])
                || ! Schema::hasColumn('event_teams', 'captain_user_id')) {
                throw new RuntimeException('Missing gameplay settings migration.');
            }
            foreach (['live_rounds', 'play_attempts', 'play_suggestions', 'play_commands', 'score_entries'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException('Missing live gameplay migration.');
                }
            }
        });
        $check('M6 catalogue and statistics schema', function (): void {
            $columns = [
                'catalogue_items' => ['id', 'owner_id', 'creation_key'],
                'catalogue_versions' => ['id', 'catalogue_item_id', 'revision', 'snapshot', 'status', 'access'],
                'catalogue_media' => ['catalogue_version_id', 'kind', 'path', 'sha256'],
                'trivia_questions' => ['catalogue_version_id'],
                'live_rounds' => ['catalogue_version_id', 'category_name', 'difficulty', 'contestant_count', 'answer_deadline_at'],
                'round_exposures' => ['live_round_id', 'contestant_id', 'user_id'],
                'event_standings' => ['trivia_event_id', 'contestant_id', 'points', 'place', 'completed_at'],
            ];
            foreach ($columns as $table => $required) {
                if (! Schema::hasColumns($table, $required)) {
                    throw new RuntimeException('Missing catalogue or statistics migration.');
                }
            }
        });
        $check('M6.2.1 catalogue authoring schema', function (): void {
            if (! Schema::hasColumns('catalogue_versions', [
                'subcategory', 'language', 'translation_of_id', 'audience', 'education_level',
                'country', 'geographic_relevance', 'supporting_references', 'copyright',
                'recommended_correct_points', 'recommended_incorrect_penalty',
                'valid_from', 'valid_until', 'review_on', 'submission_key', 'request_hash',
            ])) {
                throw new RuntimeException('Missing catalogue authoring migration.');
            }
        });
        $check('Question classification schema', function (): void {
            if (! Schema::hasColumn('catalogue_versions', 'audience_tags')
                || ! Schema::hasColumns('trivia_questions', ['audience_tags', 'education_level', 'country'])) {
                throw new RuntimeException('Missing question classification migration.');
            }
        });
        $check('M6.2.2 catalogue import schema', function (): void {
            $columns = [
                'catalogue_provider_settings' => ['id', 'provider_id', 'enabled', 'config'],
                'catalogue_import_batches' => ['id', 'user_id', 'provider_id', 'submission_key', 'request_hash', 'provider_state', 'pending_page', 'requires_enrichment'],
                'catalogue_import_items' => ['id', 'batch_id', 'user_id', 'raw_payload', 'candidate', 'validation_errors', 'source_hash', 'canonical_key', 'duplicate_of_id', 'promotion_key'],
                'catalogue_versions' => ['import_provenance'],
            ];
            foreach ($columns as $table => $required) {
                if (! Schema::hasColumns($table, $required)) {
                    throw new RuntimeException('Missing catalogue import migration.');
                }
            }
        });
        $check('M6.2.3 catalogue API schema', function (): void {
            $columns = [
                'catalogue_api_tokens' => ['id', 'user_id', 'token_hash', 'scopes', 'expires_at', 'revoked_at'],
                'catalogue_api_activities' => ['id', 'request_id', 'token_id', 'route_pattern', 'status'],
                'catalogue_review_requests' => ['id', 'user_id', 'status', 'requested_checks', 'source_fingerprint', 'pending_key', 'submission_key'],
                'catalogue_versions' => ['text_fingerprint'],
                'catalogue_import_items' => ['text_fingerprint'],
            ];
            foreach ($columns as $table => $required) {
                if (! Schema::hasColumns($table, $required)) {
                    throw new RuntimeException('Missing catalogue API migration.');
                }
            }
        });
        $check('M6.2.4 AI generation and MCP schema', function (): void {
            $columns = [
                'catalogue_ai_settings' => ['id', 'provider_id', 'api_key', 'model', 'max_output_tokens', 'daily_request_limit', 'author_daily_request_limit', 'max_active_requests'],
                'catalogue_generations' => ['id', 'user_id', 'api_token_id', 'schedule_id', 'status', 'input', 'provider_snapshot', 'saved_response', 'import_batch_id', 'call_started_at'],
                'catalogue_generation_calls' => ['id', 'generation_id', 'attempt', 'status', 'started_at'],
                'catalogue_generation_schedules' => ['id', 'user_id', 'api_token_id', 'brief', 'active', 'next_run_at'],
                'catalogue_oauth_clients' => ['id', 'secret_hash', 'redirect_uris', 'scopes', 'revoked_at'],
                'catalogue_oauth_grants' => ['id', 'client_id', 'user_id', 'resource', 'scopes', 'expires_at', 'revoked_at'],
                'catalogue_oauth_codes' => ['id', 'grant_id', 'secret_hash', 'code_challenge', 'used_at'],
                'catalogue_oauth_refresh_tokens' => ['id', 'grant_id', 'secret_hash', 'scopes', 'expires_at', 'used_at'],
                'catalogue_api_tokens' => ['oauth_grant_id', 'resource'],
            ];
            foreach ($columns as $table => $required) {
                if (! Schema::hasColumns($table, $required)) {
                    throw new RuntimeException('Missing AI generation or MCP migration.');
                }
            }
        });
        $check('M6.2.5 AI review schema', function (): void {
            $columns = [
                'catalogue_review_settings' => ['id', 'provider_id', 'enabled', 'api_key', 'model', 'image_model', 'max_output_tokens', 'daily_request_limit', 'author_daily_request_limit', 'max_active_requests'],
                'catalogue_review_calls' => ['id', 'review_request_id', 'status', 'started_at'],
                'catalogue_review_requests' => ['source_snapshot', 'result', 'graphic_path', 'graphic_mime', 'graphic_size_bytes', 'graphic_sha256'],
            ];
            foreach ($columns as $table => $required) {
                if (! Schema::hasColumns($table, $required)) {
                    throw new RuntimeException('Missing AI review migration.');
                }
            }
        });
        $check('XLSX import support', function (): void {
            $setting = CatalogueProviderSetting::query()->where('provider_id', 'xlsx')->first();
            if ($setting !== null && ! $setting->enabled) {
                $this->line('XLSX provider is disabled; archive support check skipped.');

                return;
            }
            if (! class_exists(\ZipArchive::class) || ! class_exists(\DOMDocument::class)) {
                $this->line('Enable the PHP zip and DOM extensions, or disable the XLSX catalogue provider.');
                throw new RuntimeException('Enable the PHP zip and DOM extensions for XLSX imports.');
            }
        });
        $check('Private question media read/write/delete', function (): void {
            if (config('filesystems.disks.'.QuestionMedia::DISK.'.driver') !== 'local'
                || config('filesystems.disks.'.QuestionMedia::DISK.'.serve')
                || config('filesystems.disks.'.QuestionMedia::DISK.'.visibility') !== 'private') {
                throw new RuntimeException('Expected a private local media disk.');
            }

            $disk = Storage::disk(QuestionMedia::DISK);
            $root = realpath($disk->path(''));
            $public = realpath(public_path());
            if ($root === false || $public === false || $root === $public || str_starts_with($root, $public.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Media storage must be outside the document root.');
            }

            $path = '.doctor-'.Str::uuid().'.tmp';
            $payload = (string) Str::uuid();
            try {
                if (! $disk->put($path, $payload) || $disk->get($path) !== $payload) {
                    throw new RuntimeException('Media storage round trip failed.');
                }
            } finally {
                if ($disk->exists($path) && ! $disk->delete($path)) {
                    throw new RuntimeException('Media probe cleanup failed.');
                }
            }
        });
        $check('Redis connection', fn () => Redis::connection()->ping());
        $check('Redis cache read/write', function (): void {
            $cache = Cache::store('redis');
            $key = 'm0-doctor:'.Str::uuid();
            try {
                $cache->put($key, 'ready', 30);
                if ($cache->get($key) !== 'ready') {
                    throw new RuntimeException('Redis round trip failed.');
                }
            } finally {
                $cache->forget($key);
            }
        });
        $check('Redis queue configuration', function (): void {
            if (config('queue.default') !== 'redis' || ! config('queue.connections.redis.after_commit')) {
                throw new RuntimeException('Expected a Redis queue with after_commit enabled.');
            }
        });
        $check('Reverb configuration', function (): void {
            if (config('broadcasting.default') !== 'reverb') {
                throw new RuntimeException('Expected Reverb.');
            }
            foreach (['key', 'secret', 'app_id'] as $field) {
                if (! config('broadcasting.connections.reverb.'.$field)) {
                    throw new RuntimeException('Missing Reverb configuration.');
                }
            }
        });
        $this->line('Run the home-page delivery check or npm run smoke to verify a running queue worker and WebSocket delivery.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
