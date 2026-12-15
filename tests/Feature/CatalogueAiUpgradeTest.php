<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Models\CatalogueApiActivity;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueItem;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueAiUpgradeTest extends TestCase
{
    public function test_generation_and_oauth_upgrade_and_rollback_preserve_existing_content_history_and_credentials(): void
    {
        config(['database.connections.ai_upgrade' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('ai_upgrade');
        Schema::clearResolvedInstance('db.schema');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_16_010000') {
                (require $file)->up();
            }
        }
        $this->assertFalse(Schema::hasColumn('catalogue_api_tokens', 'oauth_grant_id'));
        $author = User::factory()->create(['can_create_events' => true]);
        $issued = app(CatalogueApiTokens::class)->issue($author, ['name' => 'Existing integration', 'scopes' => ['catalogue:read']]);
        $this->assertSame($author->id, app(CatalogueApiTokens::class)->authenticate($issued->plainTextToken)->user_id);
        $event = TriviaEvent::factory()->create(['created_by' => $author->id, 'state' => 'completed']);
        $item = new CatalogueItem;
        $item->forceFill(['owner_id' => $author->id, 'creation_key' => hash('sha256', 'pre-generation-item')])->save();
        $version = $item->versions()->make();
        $version->forceFill([
            'revision' => 1, 'status' => 'published', 'access' => 'free',
            'prompt' => 'An existing question before native AI', 'answer_type' => 'text',
            'country' => null, 'education_level' => 'Grade 6', 'audience_tags' => ['Families'],
            'source' => 'Preserved source', 'licence' => 'Preserved licence',
            'snapshot' => ['exact_answer' => 'Preserved answer', 'options' => []],
            'import_provenance' => ['provider_id' => 'json', 'source' => 'Previous attribution'],
            'created_at' => now()->subMonth(), 'updated_at' => now()->subWeek(),
        ])->save();
        $media = $version->media()->create(['kind' => 'prompt', 'position' => 1, 'path' => Str::uuid7().'.png',
            'mime' => 'image/png', 'size_bytes' => 100, 'sha256' => hash('sha256', 'preserved-image')]);
        $question = $event->questions()->make(['prompt' => $version->prompt, 'answer_type' => 'text', 'exact_answer' => 'Preserved answer']);
        $question->forceFill(['position' => 1, 'catalogue_version_id' => $version->id])->save();
        $round = $event->liveRounds()->make();
        $round->forceFill([
            'trivia_question_id' => $question->id, 'catalogue_version_id' => $version->id,
            'state' => 'revealed', 'position' => 1, 'duration_seconds' => 30,
            'opened_at' => now()->subMinute(), 'question_snapshot' => ['prompt' => $question->prompt],
            'answer_snapshot' => ['exact_answer' => 'Preserved answer'],
        ])->save();
        $batch = new CatalogueImportBatch;
        $batch->forceFill([
            'user_id' => $author->id, 'provider_id' => 'json', 'provider_version' => '1', 'status' => 'complete',
            'submission_key' => (string) Str::uuid7(), 'request_hash' => hash('sha256', 'previous-batch'),
            'requested_count' => 1, 'processed_count' => 1, 'valid_count' => 1,
        ])->save();
        $candidate = ['prompt' => 'Previously imported source question', 'answer_type' => 'text', 'exact_answer' => 'Existing staged answer'];
        $import = $batch->items()->make();
        $import->forceFill([
            'user_id' => $author->id, 'position' => 1, 'status' => 'pending_review',
            'source_hash' => hash('sha256', 'original-source'), 'canonical_key' => hash('sha256', 'original-canonical'),
            'raw_payload' => $candidate, 'candidate' => $candidate, 'validation_errors' => [],
            'provenance' => ['source' => 'Existing attribution'], 'promotion_key' => (string) Str::uuid7(),
        ])->save();
        $activity = new CatalogueApiActivity;
        $activity->forceFill(['request_id' => (string) Str::uuid7(), 'token_id' => $issued->token->id, 'user_id' => $author->id,
            'route_pattern' => 'api/v1/catalogue/questions', 'method' => 'GET', 'status' => 200, 'duration_ms' => 10, 'created_at' => now()])->save();
        $preserved = collect([$author, $issued->token, $activity, $event, $item, $version, $media, $question, $round, $batch, $import])
            ->map(fn ($model) => [$model, $model->fresh()->getAttributes()]);
        $generation = require database_path('migrations/2026_12_16_010000_create_catalogue_generation.php');
        $oauth = require database_path('migrations/2026_12_16_020000_create_catalogue_oauth.php');
        foreach (['upgrade', 'rollback', 're-upgrade'] as $stage) {
            if ($stage === 'rollback') {
                $oauth->down();
                $generation->down();
                $this->assertFalse(Schema::hasColumn('catalogue_api_tokens', 'oauth_grant_id'));
                $this->assertFalse(Schema::hasTable('catalogue_generations'));
            } else {
                $generation->up();
                $oauth->up();
                foreach (['catalogue_ai_settings', 'catalogue_generation_schedules', 'catalogue_generations', 'catalogue_generation_calls',
                    'catalogue_oauth_clients', 'catalogue_oauth_grants', 'catalogue_oauth_codes', 'catalogue_oauth_refresh_tokens'] as $table) {
                    $this->assertDatabaseCount($table, 0);
                }
                $this->assertNull($issued->token->fresh()->oauth_grant_id);
                $this->assertNull($issued->token->fresh()->resource);
            }
            foreach ($preserved as [$model, $attributes]) {
                $this->assertSame($attributes, array_intersect_key($model->fresh()->getAttributes(), $attributes), $stage);
            }
            $this->assertSame($author->id, app(CatalogueApiTokens::class)->authenticate($issued->plainTextToken)->user_id, $stage);
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'), $stage);
        }
        app(CatalogueApiTokens::class)->revoke($author, $issued->token);
        $this->assertNull(app(CatalogueApiTokens::class)->authenticate($issued->plainTextToken));
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('live_rounds', 1);
        $this->assertDatabaseCount('catalogue_import_items', 1);
    }
}
