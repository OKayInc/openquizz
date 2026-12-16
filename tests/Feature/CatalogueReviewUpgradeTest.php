<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\ManageCatalogue;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueReviewUpgradeTest extends TestCase
{
    public function test_upgrade_preserves_old_review_intent_history_and_permissions_without_starting_paid_work(): void
    {
        Queue::fake();
        config(['database.connections.review_upgrade' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('review_upgrade');
        Schema::clearResolvedInstance('db.schema');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_16_030000') {
                (require $file)->up();
            }
        }
        $author = User::factory()->create(['can_create_events' => true]);
        $event = TriviaEvent::factory()->create(['created_by' => $author->id, 'state' => 'completed']);
        $version = app(ManageCatalogue::class)->save($author, null, [
            'prompt' => 'Which answer must survive the review upgrade?', 'answer_type' => 'text',
            'exact_answer' => 'The existing answer', 'submission_key' => (string) Str::uuid7(),
        ]);
        $token = app(CatalogueApiTokens::class)->issue($author, [
            'name' => 'Existing review integration', 'scopes' => ['reviews:request'],
        ])->token;
        $id = (string) Str::uuid7();
        DB::table('catalogue_review_requests')->insert([
            'id' => $id, 'user_id' => $author->id, 'api_token_id' => $token->id,
            'catalogue_version_id' => $version->id,
            'status' => 'awaiting_provider', 'requested_checks' => json_encode(['accuracy']),
            'source_fingerprint' => hash('sha256', 'preserved question'),
            'pending_key' => hash('sha256', 'preserved pending intent'),
            'submission_key' => (string) Str::uuid7(), 'request_hash' => hash('sha256', 'preserved request'),
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);
        $before = (array) DB::table('catalogue_review_requests')->find($id);
        $oldToken = $token->fresh()->getAttributes();
        $oldEvent = $event->fresh()->getAttributes();
        $oldVersion = $version->fresh()->getAttributes();
        $migration = require database_path('migrations/2026_12_16_030000_add_catalogue_ai_review.php');
        $migration->up();

        foreach (['after upgrade', 'after rollback'] as $stage) {
            $this->assertSame($before, array_intersect_key((array) DB::table('catalogue_review_requests')->find($id), $before), $stage);
            $this->assertSame($oldToken, $token->fresh()->getAttributes(), $stage);
            $this->assertSame($oldEvent, $event->fresh()->getAttributes(), $stage);
            $this->assertSame($oldVersion, $version->fresh()->getAttributes(), $stage);
            $this->assertSame([], DB::select('PRAGMA foreign_key_check'), $stage);
            if ($stage === 'after upgrade') {
                $this->assertDatabaseCount('catalogue_review_calls', 0);
                $this->assertDatabaseCount('catalogue_review_settings', 0);
                $this->assertNull(DB::table('catalogue_review_requests')->where('id', $id)->value('execution_token_id'));
                $migration->down();
            }
        }
        $migration->up();
        $this->assertFalse($token->fresh()->permits('reviews:write'));
        Queue::assertNothingPushed();
    }
}
