<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueApiActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake(QuestionMedia::DISK);
        $this->author = User::factory()->create(['can_create_events' => true]);
    }

    private function headers(array $scopes, ?User $actor = null, ?string $key = null): array
    {
        $actor ??= $this->author;
        sort($scopes);
        $identity = $actor->id.'|'.implode(',', $scopes);
        $this->tokens[$identity] ??= app(CatalogueApiTokens::class)->issue($actor, [
            'name' => 'Actions fixture', 'scopes' => $scopes,
        ])->plainTextToken;

        return ['Authorization' => 'Bearer '.$this->tokens[$identity], 'Accept' => 'application/json',
            ...($key === null ? [] : ['Idempotency-Key' => $key])];
    }

    private function question(array $changes = []): array
    {
        return array_replace([
            'prompt' => 'Which item is the private fixture?', 'answer_type' => 'text',
            'exact_answer' => 'Private fixture answer', 'source' => 'Original fixture', 'licence' => 'CC0 1.0',
        ], $changes);
    }

    private function version(array $changes = [], ?User $actor = null): CatalogueVersion
    {
        return app(ManageCatalogue::class)->save($actor ?? $this->author, null, [
            ...$this->question($changes), 'submission_key' => (string) Str::uuid7(),
        ]);
    }

    private function item(array $changes = [], ?User $actor = null): CatalogueImportItem
    {
        $batch = app(CatalogueImports::class)->startFile($actor ?? $this->author, 'json',
            UploadedFile::fake()->createWithContent('source.json', json_encode(['questions' => [$this->question($changes)]])),
            ['submission_key' => (string) Str::uuid7()],
        );

        return $batch->items()->firstOrFail();
    }

    public function test_duplicate_check_returns_only_own_latest_catalogue_and_scoped_staging(): void
    {
        $old = $this->version();
        $latest = app(ManageCatalogue::class)->save($this->author, $old, [
            ...$this->question(), 'submission_key' => (string) Str::uuid7(),
            'fingerprint' => ManageCatalogue::fingerprint($old),
        ]);
        $item = $this->item();
        $other = User::factory()->create(['can_create_events' => true]);
        $foreign = $this->version([], $other);
        $foreignItem = $this->item([], $other);
        $headers = $this->headers(['catalogue:read']);
        $payload = ['question' => $this->question()];
        $response = $this->postJson('/api/v1/duplicates', $payload, $headers)->assertOk()
            ->assertJsonCount(1, 'data.catalogue_matches')->assertJsonPath('data.catalogue_matches.0.id', $latest->id)
            ->assertJsonPath('data.imports_checked', false)->assertJsonCount(0, 'data.import_matches')
            ->assertJsonPath('data.media_compared', false);
        foreach ([$old->id, $foreign->id, $foreignItem->id, $latest->snapshot['exact_answer']] as $private) {
            $response->assertDontSee($private);
        }
        $this->postJson('/api/v1/duplicates', $payload, $this->headers(['catalogue:read', 'imports:read']))
            ->assertOk()->assertJsonPath('data.imports_checked', true)
            ->assertJsonCount(1, 'data.import_matches')->assertJsonPath('data.import_matches.0.id', $item->id);
        $this->postJson('/api/v1/duplicates', $payload, $this->headers(['imports:read']))->assertForbidden();
        $this->postJson('/api/v1/duplicates', ['question' => $this->question(['exact_answer' => 'Different answer'])], $headers)
            ->assertOk()->assertJsonCount(0, 'data.catalogue_matches');
        Http::assertNothingSent();
    }

    public function test_duplicate_check_cannot_probe_published_or_paid_answers_from_another_author(): void
    {
        $other = User::factory()->create(['can_create_events' => true]);
        $foreign = $this->version(['access' => 'paid'], $other);
        app(QuestionCatalogue::class)->moderate($other, $foreign, 'submit');
        app(QuestionCatalogue::class)->moderate(User::factory()->owner()->create(), $foreign, 'approve');
        $this->postJson('/api/v1/duplicates', ['question' => $this->question()], $this->headers(['catalogue:read']))
            ->assertOk()->assertJsonCount(0, 'data.catalogue_matches')->assertDontSee($foreign->id);
    }

    public function test_duplicate_fingerprints_ignore_multiple_choice_order_and_optional_empty_alternatives(): void
    {
        $choice = $this->question(['answer_type' => 'multiple_choice', 'options' => ['First', 'Correct', 'Third'], 'correct_option' => 1]);
        unset($choice['exact_answer']);
        $version = $this->version($choice);
        $item = $this->item($choice);
        $headers = $this->headers(['catalogue:read', 'imports:read']);
        $this->postJson('/api/v1/duplicates', ['question' => array_replace($choice, [
            'options' => ['Third', 'First', 'Correct'], 'correct_option' => 2,
        ])], $headers)->assertOk()->assertJsonPath('data.catalogue_matches.0.id', $version->id)
            ->assertJsonPath('data.import_matches.0.id', $item->id);
        $text = $this->version(['alternative_answers' => null]);
        foreach ([[], ['alternative_answers' => null], ['alternative_answers' => []]] as $fields) {
            $this->postJson('/api/v1/duplicates', ['question' => $this->question($fields)], $headers)
                ->assertOk()->assertJsonPath('data.catalogue_matches.0.id', $text->id);
        }
    }

    public function test_duplicate_check_is_bounded_and_rejects_privileged_or_incomplete_questions(): void
    {
        $headers = $this->headers(['catalogue:read']);
        $this->version();
        $this->version();
        $this->postJson('/api/v1/duplicates', ['question' => $this->question(), 'limit' => 1], $headers)
            ->assertOk()->assertJsonCount(1, 'data.catalogue_matches')->assertJsonPath('data.more_catalogue_matches', true);
        foreach ([0, 51, 'arbitrary', []] as $limit) {
            $this->postJson('/api/v1/duplicates', ['question' => $this->question(), 'limit' => $limit], $headers)->assertUnprocessable();
        }
        $this->postJson('/api/v1/duplicates', ['question' => $this->question(['owner_id' => $this->author->id])], $headers)->assertUnprocessable();
        $this->postJson('/api/v1/duplicates', ['question' => $this->question([
            'answer_type' => 'multiple_choice', 'options' => ['Only text', null], 'correct_option' => 0,
        ])], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('catalogue_versions', 2);
    }

    public function test_review_request_records_all_checks_without_running_ai_or_changing_content(): void
    {
        $version = $this->version();
        $before = $version->fresh()->getAttributes();
        $headers = $this->headers(['reviews:request'], key: (string) Str::uuid7());
        $response = $this->postJson('/api/v1/review-requests', [
            'target_type' => 'catalogue_version', 'target_id' => $version->id,
        ], $headers)->assertAccepted()->assertJsonPath('data.status', 'awaiting_provider')
            ->assertJsonPath('data.processing_available', false)->assertJsonPath('data.result', null)
            ->assertJsonCount(7, 'data.checks');
        $review = CatalogueReviewRequest::findOrFail($response->json('data.id'));
        $this->assertTrue(Str::isUuid($review->id, 7));
        $this->assertEqualsCanonicalizing(CatalogueReviews::CHECKS, $review->requested_checks);
        $this->assertSame($before, $version->fresh()->getAttributes());
        $response->assertDontSee('Private fixture answer');
        foreach (['user_id', 'api_token_id', 'submission_key', 'source_fingerprint', 'request_hash', 'pending_key'] as $field) {
            $this->assertArrayNotHasKey($field, $response->json('data'));
        }
        $this->getJson('/api/v1/review-requests/'.$review->id, $headers)->assertOk()->assertJsonPath('data.id', $review->id);
        $this->getJson('/api/v1/review-requests?per_page=1', $headers)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $review->id);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_review_idempotency_is_author_scoped_and_prevents_duplicate_pending_requests(): void
    {
        $version = $this->version();
        $key = (string) Str::uuid7();
        $headers = $this->headers(['reviews:request'], key: $key);
        $payload = ['target_type' => 'catalogue_version', 'target_id' => $version->id, 'checks' => ['accuracy', 'wording']];
        $first = $this->postJson('/api/v1/review-requests', $payload, $headers)->assertAccepted();
        $this->postJson('/api/v1/review-requests', array_replace($payload, ['checks' => ['wording', 'accuracy']]), $headers)
            ->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->postJson('/api/v1/review-requests', array_replace($payload, ['checks' => ['scoring']]), $headers)->assertConflict();
        $this->postJson('/api/v1/review-requests', $payload, $this->headers(['reviews:request'], key: (string) Str::uuid7()))->assertConflict();
        $this->assertDatabaseCount('catalogue_review_requests', 1);
        $other = User::factory()->create(['can_create_events' => true]);
        $otherVersion = $this->version([], $other);
        $this->postJson('/api/v1/review-requests', array_replace($payload, ['target_id' => $otherVersion->id]),
            $this->headers(['reviews:request'], $other, $key))->assertAccepted();
        $this->assertDatabaseCount('catalogue_review_requests', 2);
    }

    public function test_only_the_target_owner_can_request_or_inspect_a_review_even_as_system_owner(): void
    {
        $version = $this->version();
        $item = $this->item();
        $headers = $this->headers(['reviews:request'], key: (string) Str::uuid7());
        $review = $this->postJson('/api/v1/review-requests', ['target_type' => 'import_item', 'target_id' => $item->id], $headers)
            ->assertAccepted()->json('data.id');
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $outside = $this->headers(['reviews:request'], $outsider, (string) Str::uuid7());
            foreach (['catalogue_version' => $version->id, 'import_item' => $item->id] as $type => $id) {
                $this->postJson('/api/v1/review-requests', ['target_type' => $type, 'target_id' => $id], $outside)->assertNotFound();
            }
            $this->getJson('/api/v1/review-requests/'.$review, $outside)->assertNotFound();
            $this->getJson('/api/v1/review-requests', $outside)->assertOk()->assertJsonCount(0, 'data');
        }
        $this->getJson('/api/v1/review-requests/'.$review, $this->headers(['catalogue:read']))->assertForbidden();
        $this->assertDatabaseCount('catalogue_review_requests', 1);
    }

    public function test_review_request_does_not_unlock_ai_required_imports(): void
    {
        $item = $this->item();
        $item->forceFill(['status' => 'pending_ai', 'requires_enrichment' => true])->save();
        $headers = $this->headers(['reviews:request', 'imports:write'], key: (string) Str::uuid7());
        $this->postJson('/api/v1/review-requests', ['target_type' => 'import_item', 'target_id' => $item->id], $headers)->assertAccepted();
        $this->postJson('/api/v1/imports/'.$item->batch_id.'/items/'.$item->id.'/promote', [], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('item');
        $this->assertSame('pending_ai', $item->fresh()->status);
        $this->assertTrue($item->fresh()->requires_enrichment);
        $this->assertNull($item->fresh()->enrichment);
        $this->assertDatabaseCount('catalogue_versions', 0);
        Queue::assertNothingPushed();
    }

    public function test_review_validation_requires_scope_uuid_and_supported_checks_and_rejects_status_injection(): void
    {
        $version = $this->version();
        $payload = ['target_type' => 'catalogue_version', 'target_id' => $version->id];
        $headers = $this->headers(['reviews:request'], key: (string) Str::uuid7());
        foreach ([['checks' => []], ['checks' => ['unsupported']], ['checks' => ['accuracy', 'accuracy']],
            ['status' => 'approved'], ['result' => ['approved' => true]], ['target_type' => 'user'],
            ['target_id' => 'not-an-id'], ['submission_key' => (string) Str::uuid7()]] as $changes) {
            $this->postJson('/api/v1/review-requests', array_replace($payload, $changes), $headers)->assertUnprocessable();
        }
        $this->postJson('/api/v1/review-requests', $payload, $this->headers(['reviews:request']))->assertUnprocessable();
        $this->postJson('/api/v1/review-requests', $payload, $this->headers(['catalogue:write'], key: (string) Str::uuid7()))->assertForbidden();
        $this->assertDatabaseCount('catalogue_review_requests', 0);
    }

    public function test_inactive_targets_cannot_create_reviews_and_confirmed_purge_includes_integration_records(): void
    {
        $version = $this->version();
        app(ManageCatalogue::class)->retire($this->author, $version);
        $headers = $this->headers(['reviews:request'], key: (string) Str::uuid7());
        $this->postJson('/api/v1/review-requests', ['target_type' => 'catalogue_version', 'target_id' => $version->id], $headers)->assertConflict();
        $item = $this->item();
        foreach (['rejected', 'imported', 'duplicate'] as $status) {
            $item->forceFill(['status' => $status])->save();
            $this->postJson('/api/v1/review-requests', ['target_type' => 'import_item', 'target_id' => $item->id], $headers)->assertConflict();
        }
        $item->forceFill(['status' => 'invalid'])->save();
        $this->postJson('/api/v1/review-requests', ['target_type' => 'import_item', 'target_id' => $item->id], $headers)->assertAccepted();
        $this->artisan('trivia:purge-users')
            ->expectsConfirmation('Permanently delete every listed record?', 'yes')->assertSuccessful();
        $this->assertDatabaseCount('catalogue_review_requests', 0);
        $this->assertDatabaseCount('catalogue_api_tokens', 0);
        $this->assertDatabaseCount('catalogue_api_activities', 0);
        $this->assertSame(0, DB::table('users')->count());
    }
}
