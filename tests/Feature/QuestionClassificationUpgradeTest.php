<?php

namespace Tests\Feature;

use App\Models\CatalogueItem;
use App\Models\CatalogueVersion;
use App\Models\TriviaEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuestionClassificationUpgradeTest extends TestCase
{
    public function test_classification_upgrade_preserves_legacy_values_event_copies_and_history(): void
    {
        config(['database.connections.classification_upgrade' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('classification_upgrade');
        Schema::clearResolvedInstance('db.schema');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_15_010000') {
                (require $file)->up();
            }
        }

        $event = TriviaEvent::factory()->create(['state' => 'completed']);
        $item = new CatalogueItem;
        $item->forceFill(['owner_id' => $event->created_by, 'creation_key' => hash('sha256', 'legacy-classification')])->save();
        $version = $item->versions()->make();
        $version->forceFill([
            'revision' => 1, 'status' => 'published', 'access' => 'free',
            'prompt' => 'Existing catalogue question', 'answer_type' => 'text',
            'audience' => 'Families, adults', 'education_level' => 'Ontario senior level', 'country' => null,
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
        $versionBefore = $version->fresh()->getAttributes();
        $questionBefore = $question->fresh()->getAttributes();
        $roundBefore = $round->fresh()->getAttributes();
        $mediaBefore = $media->fresh()->getAttributes();

        $migration = require database_path('migrations/2026_12_15_010000_add_question_classification.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('catalogue_versions', 'audience_tags'));
        $this->assertTrue(Schema::hasColumns('trivia_questions', ['audience_tags', 'education_level', 'country']));
        $this->assertNull($version->fresh()->audience_tags);
        foreach (['audience_tags', 'education_level', 'country'] as $field) {
            $this->assertNull($question->fresh()->{$field});
        }

        foreach (['after upgrade', 'after rollback'] as $stage) {
            $this->assertSame($versionBefore, array_intersect_key($version->fresh()->getAttributes(), $versionBefore), $stage);
            $this->assertSame($questionBefore, array_intersect_key($question->fresh()->getAttributes(), $questionBefore), $stage);
            $this->assertSame($roundBefore, $round->fresh()->getAttributes(), $stage);
            $this->assertSame($mediaBefore, $media->fresh()->getAttributes(), $stage);
            $this->assertSame('Families, adults', CatalogueVersion::findOrFail($version->id)->audience);
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'), $stage);
            if ($stage === 'after upgrade') {
                $migration->down();
                $this->assertFalse(Schema::hasColumn('catalogue_versions', 'audience_tags'));
                foreach (['audience_tags', 'education_level', 'country'] as $field) {
                    $this->assertFalse(Schema::hasColumn('trivia_questions', $field));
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
