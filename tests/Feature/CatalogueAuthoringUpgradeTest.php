<?php

namespace Tests\Feature;

use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueAuthoringUpgradeTest extends TestCase
{
    public function test_authoring_migration_preserves_catalogue_media_and_played_versions_in_both_directions(): void
    {
        config(['database.connections.catalogue_upgrade' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('catalogue_upgrade');
        Schema::clearResolvedInstance('db.schema');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_14_010000') {
                (require $file)->up();
            }
        }

        $event = TriviaEvent::factory()->create(['state' => 'completed']);
        $item = new CatalogueItem;
        $item->forceFill(['owner_id' => $event->created_by, 'creation_key' => hash('sha256', 'old-catalogue-item')])->save();
        $version = $item->versions()->make();
        $version->forceFill([
            'revision' => 1, 'status' => 'published', 'access' => 'free',
            'prompt' => 'Existing catalogue question', 'answer_type' => 'text',
            'snapshot' => ['exact_answer' => 'Preserved answer', 'options' => []],
        ])->save();
        $media = $version->media()->create([
            'kind' => 'prompt', 'position' => 1, 'path' => Str::uuid7().'.png',
            'mime' => 'image/png', 'size_bytes' => 100, 'sha256' => hash('sha256', 'fixture-image'),
        ]);
        $question = $event->questions()->make([
            'prompt' => 'Existing event question', 'answer_type' => 'text', 'exact_answer' => 'Preserved answer',
        ]);
        $question->forceFill(['position' => 1, 'catalogue_version_id' => $version->id])->save();
        $round = $event->liveRounds()->make();
        $round->forceFill([
            'trivia_question_id' => $question->id, 'catalogue_version_id' => $version->id,
            'state' => 'revealed', 'position' => 1, 'duration_seconds' => 30,
            'opened_at' => now()->subMinute(), 'question_snapshot' => ['prompt' => $question->prompt],
            'answer_snapshot' => ['exact_answer' => 'Preserved answer'],
        ])->save();
        $migration = require database_path('migrations/2026_12_14_010000_add_catalogue_authoring.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('catalogue_versions', 'translation_of_id'));
        $this->assertNull($version->fresh()->language);

        foreach (['after upgrade', 'after rollback'] as $stage) {
            $this->assertDatabaseHas('catalogue_versions', ['id' => $version->id, 'prompt' => 'Existing catalogue question']);
            $this->assertDatabaseHas('catalogue_media', ['id' => $media->id, 'catalogue_version_id' => $version->id]);
            $this->assertDatabaseHas('trivia_questions', ['id' => $question->id, 'catalogue_version_id' => $version->id]);
            $this->assertDatabaseHas('live_rounds', ['id' => $round->id, 'catalogue_version_id' => $version->id]);
            $this->assertSame('Preserved answer', CatalogueVersion::findOrFail($version->id)->snapshot['exact_answer']);
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'), $stage);
            if ($stage === 'after upgrade') {
                $migration->down();
                $this->assertFalse(Schema::hasColumn('catalogue_versions', 'translation_of_id'));
            }
        }
        $migration->up();
        $this->assertDatabaseCount('catalogue_versions', 1);
        $this->assertDatabaseCount('catalogue_media', 1);
        $this->assertDatabaseCount('live_rounds', 1);
    }
}
