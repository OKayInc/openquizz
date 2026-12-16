<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueReviewSettings;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Mcp\CatalogueTools;
use App\Models\CatalogueReviewRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueReviewsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private array $credentials = [];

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
        $this->credentials[$identity] ??= app(CatalogueApiTokens::class)->issue($actor, [
            'name' => 'Review API fixture', 'scopes' => $scopes,
        ])->plainTextToken;

        return ['Authorization' => 'Bearer '.$this->credentials[$identity],
            ...($key === null ? [] : ['Idempotency-Key' => $key])];
    }

    private function question(): array
    {
        return ['prompt' => 'Which answer belongs to this private review?', 'answer_type' => 'text',
            'exact_answer' => 'Private reviewed answer', 'source' => 'Original fixture', 'licence' => 'CC0 1.0'];
    }

    private function requestReview(bool $import = false): CatalogueReviewRequest
    {
        if ($import) {
            $batch = app(CatalogueImports::class)->startFile($this->author, 'json',
                UploadedFile::fake()->createWithContent('fixture.json', json_encode(['questions' => [$this->question()]])),
                ['submission_key' => (string) Str::uuid7()]);
            $id = $batch->items()->firstOrFail()->id;
        } else {
            $id = app(ManageCatalogue::class)->save($this->author, null, [
                ...$this->question(), 'submission_key' => (string) Str::uuid7(),
            ])->id;
        }
        $response = $this->postJson('/api/v1/review-requests', [
            'target_type' => $import ? 'import_item' : 'catalogue_version', 'target_id' => $id,
        ], $this->headers(['reviews:request'], key: (string) Str::uuid7()))->assertAccepted();

        return CatalogueReviewRequest::findOrFail($response->json('data.id'));
    }

    private function configure(): void
    {
        app(CatalogueReviewSettings::class)->update(User::factory()->owner()->create(), 'openai', [
            'enabled' => true, 'api_key' => str_repeat('k', 32), 'model' => 'review-fixture',
            'image_model' => 'image-fixture', 'web_search_enabled' => false,
        ]);
    }

    public function test_old_review_permission_never_authorizes_paid_work_even_when_provider_is_enabled(): void
    {
        $this->configure();
        $review = $this->requestReview();
        $headers = $this->headers(['reviews:request']);
        foreach (['start', 'cancel', 'graphic'] as $action) {
            $this->postJson('/api/v1/review-requests/'.$review->id.'/'.$action, [], $headers)->assertForbidden();
        }
        $this->assertSame('awaiting_provider', $review->fresh()->status);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('catalogue_review_calls', 0);
    }

    public function test_explicit_write_permission_queues_once_and_returns_no_source_content(): void
    {
        $this->configure();
        $review = $this->requestReview();
        $headers = $this->headers(['reviews:write']);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson('/api/v1/review-requests/'.$review->id.'/start', [], $headers)
                ->assertAccepted()->assertJsonPath('data.status', 'queued')
                ->assertJsonPath('data.result', null)->assertDontSee('Private reviewed answer');
        }
        $this->assertDatabaseCount('catalogue_review_calls', 0);
        $this->getJson('/api/v1/review-requests/'.$review->id.'/result', $headers)->assertForbidden();
        $this->postJson('/api/v1/review-requests/'.$review->id.'/start', ['accepted' => true], $headers)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_result_requires_the_target_read_scope_and_never_exposes_another_authors_review(): void
    {
        foreach ([false, true] as $import) {
            $review = $this->requestReview($import);
            $review->status = 'complete';
            $review->result = ['question' => $this->question(), 'findings' => [], 'evidence' => [],
                'uncertainties' => [], 'graphic_brief' => null];
            $review->save();
            $url = '/api/v1/review-requests/'.$review->id;
            $this->getJson($url, $this->headers(['reviews:request']))->assertOk()
                ->assertJsonPath('data.result', null)->assertDontSee('Private reviewed answer');
            $this->getJson($url.'/result', $this->headers(['reviews:request']))->assertForbidden();
            $wrongScope = $import ? 'catalogue:read' : 'imports:read';
            $rightScope = $import ? 'imports:read' : 'catalogue:read';
            $this->getJson($url.'/result', $this->headers(['reviews:request', $wrongScope]))->assertForbidden();
            $this->getJson($url.'/result', $this->headers(['reviews:request', $rightScope]))->assertOk()
                ->assertSee('Private reviewed answer')->assertDontSee('graphic_path')->assertDontSee('api_key');
            $stranger = User::factory()->create(['can_create_events' => true]);
            $this->getJson($url.'/result', $this->headers(['reviews:request', $rightScope], $stranger))->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_mcp_separates_receipts_results_and_billable_actions_without_acceptance_tool(): void
    {
        $tools = collect(CatalogueTools::definitions())->keyBy('name');
        $this->assertSame('reviews:request', $tools['request_question_review']['scope']);
        $this->assertFalse($tools['request_question_review']['openWorld']);
        $this->assertFalse($tools['question_review_result']['write']);
        foreach (['start_question_review', 'generate_review_graphic'] as $name) {
            $this->assertSame('reviews:write', $tools[$name]['scope']);
            $this->assertTrue($tools[$name]['write']);
            $this->assertTrue($tools[$name]['openWorld']);
        }
        foreach ($tools as $tool) {
            $this->assertNotContains($tool['action'], ['accept', 'approve', 'moderate']);
        }
    }
}
