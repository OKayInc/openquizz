<?php

namespace Tests\Feature;

use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueImportsUpgradeTest extends TestCase
{
    public function test_import_upgrade_and_rollback_preserve_existing_questions_media_and_played_history(): void
    {
        config(['database.connections.import_upgrade' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('import_upgrade');
        Schema::clearResolvedInstance('db.schema');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_15_020000') {
                (require $file)->up();
            }
        }

        $event = TriviaEvent::factory()->create(['state' => 'completed']);
        $item = new CatalogueItem;
        $item->forceFill(['owner_id' => $event->created_by, 'creation_key' => hash('sha256', 'pre-import-item')])->save();
        $version = $item->versions()->make();
        $version->forceFill([
            'revision' => 1, 'status' => 'published', 'access' => 'free',
            'prompt' => 'Existing question before providers', 'answer_type' => 'text',
            'country' => null, 'education_level' => 'Grade 6', 'audience_tags' => ['Families'],
            'source' => 'Original source', 'licence' => 'Original licence',
            'snapshot' => ['exact_answer' => 'Preserved answer', 'options' => []],
        ])->save();
        $media = $version->media()->create([
            'kind' => 'prompt', 'position' => 1, 'path' => Str::uuid7().'.png',
            'mime' => 'image/png', 'size_bytes' => 100, 'sha256' => hash('sha256', 'existing-image'),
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
        $preserved = collect([$event, $item, $version, $media, $question, $round])
            ->map(fn ($model) => [$model, $model->fresh()->getAttributes()]);

        $migration = require database_path('migrations/2026_12_15_020000_create_catalogue_imports.php');
        $migration->up();
        foreach (['catalogue_provider_settings', 'catalogue_import_batches', 'catalogue_import_items'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertTrue(Schema::hasColumn('catalogue_versions', 'import_provenance'));
        $this->assertNull(CatalogueVersion::findOrFail($version->id)->import_provenance);

        foreach (['after upgrade', 'after rollback'] as $stage) {
            foreach ($preserved as [$model, $attributes]) {
                $this->assertSame($attributes, array_intersect_key($model->fresh()->getAttributes(), $attributes), $stage);
            }
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'), $stage);
            if ($stage === 'after upgrade') {
                $migration->down();
                $this->assertFalse(Schema::hasColumn('catalogue_versions', 'import_provenance'));
                foreach (['catalogue_provider_settings', 'catalogue_import_batches', 'catalogue_import_items'] as $table) {
                    $this->assertFalse(Schema::hasTable($table));
                }
            }
        }

        $migration->up();
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('catalogue_media', 1);
        $this->assertDatabaseCount('trivia_questions', 1);
        $this->assertDatabaseCount('live_rounds', 1);
    }
}
