<?php

namespace Tests\Feature;

use App\Domain\Questions\CatalogueTextIdentity;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueItem;
use App\Models\TriviaEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueApiUpgradeTest extends TestCase
{
    public function test_api_upgrade_backfills_identity_without_changing_content_imports_or_played_history(): void
    {
        config(['database.connections.api_upgrade' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('api_upgrade');
        Schema::clearResolvedInstance('db.schema');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_15_030000') {
                (require $file)->up();
            }
        }
        $event = TriviaEvent::factory()->create(['state' => 'completed']);
        $item = new CatalogueItem;
        $item->forceFill(['owner_id' => $event->created_by, 'creation_key' => hash('sha256', 'pre-api-item')])->save();
        $version = $item->versions()->make();
        $version->forceFill([
            'revision' => 1, 'status' => 'published', 'access' => 'free',
            'prompt' => 'Existing question before the API', 'answer_type' => 'text',
            'country' => null, 'education_level' => 'Grade 6', 'audience_tags' => ['Families'],
            'source' => 'Original source', 'licence' => 'Original licence',
            'snapshot' => ['exact_answer' => 'Preserved answer', 'alternative_answers' => null, 'options' => []],
            'import_provenance' => ['provider_id' => 'json', 'source' => 'Old import attribution'],
            'created_at' => now()->subMonth(), 'updated_at' => now()->subWeek(),
        ])->save();
        $media = $version->media()->create([
            'kind' => 'prompt', 'position' => 1, 'path' => Str::uuid7().'.png',
            'mime' => 'image/png', 'size_bytes' => 100, 'sha256' => hash('sha256', 'preserved-image'),
        ]);
        $question = $event->questions()->make([
            'prompt' => $version->prompt, 'answer_type' => 'text', 'exact_answer' => 'Preserved answer',
        ]);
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
            'user_id' => $event->created_by, 'provider_id' => 'json', 'provider_version' => '1',
            'status' => 'complete', 'submission_key' => (string) Str::uuid7(), 'request_hash' => hash('sha256', 'old-batch'),
            'requested_count' => 1, 'processed_count' => 1, 'valid_count' => 1,
        ])->save();
        $candidate = ['prompt' => $version->prompt, 'answer_type' => 'text', 'exact_answer' => 'Preserved answer'];
        $import = $batch->items()->make();
        $import->forceFill([
            'user_id' => $event->created_by, 'position' => 1, 'status' => 'pending_review',
            'source_hash' => hash('sha256', 'old-source-identity'), 'canonical_key' => hash('sha256', 'old-canonical'),
            'raw_payload' => $candidate, 'candidate' => $candidate, 'validation_errors' => [],
            'provenance' => ['source' => 'Original attribution'], 'promotion_key' => (string) Str::uuid7(),
        ])->save();
        $preserved = collect([$event, $item, $version, $media, $question, $round, $batch, $import])
            ->map(fn ($model) => [$model, $model->fresh()->getAttributes()]);
        $tokens = require database_path('migrations/2026_12_15_030000_create_catalogue_api_tokens.php');
        $reviews = require database_path('migrations/2026_12_15_040000_add_catalogue_api_review_requests.php');
        $tokens->up();
        $reviews->up();
        foreach (['catalogue_api_tokens', 'catalogue_api_activities', 'catalogue_review_requests'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(CatalogueTextIdentity::question($candidate), $version->fresh()->text_fingerprint);
        $this->assertSame($version->fresh()->text_fingerprint, $import->fresh()->text_fingerprint);
        foreach (['after upgrade', 'after rollback'] as $stage) {
            foreach ($preserved as [$model, $attributes]) {
                $this->assertSame($attributes, array_intersect_key($model->fresh()->getAttributes(), $attributes), $stage);
            }
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'), $stage);
            if ($stage === 'after upgrade') {
                $reviews->down();
                $tokens->down();
                $this->assertFalse(Schema::hasColumn('catalogue_versions', 'text_fingerprint'));
                $this->assertFalse(Schema::hasColumn('catalogue_import_items', 'text_fingerprint'));
            }
        }
        $tokens->up();
        $reviews->up();
        $this->assertSame($version->fresh()->text_fingerprint, $import->fresh()->text_fingerprint);
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('live_rounds', 1);
        $this->assertDatabaseCount('catalogue_import_items', 1);
    }
}
