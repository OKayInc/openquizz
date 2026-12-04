<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(QuestionMedia::DISK);
        $this->withoutVite();
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('image.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAXcAAAAASUVORK5CYII='));
    }

    private function mediaEvent(): TriviaEvent
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.questions.store', $event), [
            'prompt' => 'Image question',
            'answer_type' => 'multiple_choice',
            'options' => [null, 'Other'],
            'correct_option' => '0',
            'question_images' => [$this->png()],
            'option_images' => [0 => $this->png()],
        ])->assertRedirect();

        return $event;
    }

    public function test_clean_content_and_incomplete_drafts_are_accepted(): void
    {
        TriviaEvent::factory()->create();
        $event = $this->mediaEvent();
        $this->patch(route('events.publication.change', $event), ['action' => 'publish'])->assertRedirect();
        $this->artisan('trivia:audit-content')
            ->expectsOutputToContain('incomplete drafts (allowed): 1; scheduled: 1')
            ->expectsOutput('Media references: 2; unreferenced files: 0.')
            ->assertSuccessful();
    }

    public function test_audit_reports_corrupt_missing_and_unreferenced_files_without_mutation(): void
    {
        $event = $this->mediaEvent();
        $question = $event->questions()->sole();
        $image = $question->images->first();
        $option = $question->options->first();
        $disk = Storage::disk(QuestionMedia::DISK);
        $disk->put($image->path, str_repeat('x', $image->size_bytes));
        $disk->delete($option->image_path);
        $disk->put('orphan.png', 'unreferenced');
        $files = $disk->allFiles();

        $this->artisan('trivia:audit-content')
            ->expectsOutputToContain('checksum mismatch')
            ->expectsOutputToContain('missing file')
            ->expectsOutputToContain('Unreferenced private file')
            ->assertFailed();
        $this->assertSame($files, $disk->allFiles());
        $this->assertSame(str_repeat('x', $image->size_bytes), $disk->get($image->path));
        $this->assertDatabaseCount('question_images', 1);
        $this->assertDatabaseCount('question_options', 2);
    }

    public function test_shared_media_and_invalid_scheduled_event_are_flagged(): void
    {
        $event = $this->mediaEvent();
        $question = $event->questions()->sole();
        $this->patch(route('events.publication.change', $event), ['action' => 'publish'])->assertRedirect();
        $image = $question->images->first();
        $option = $question->options->first();
        DB::table('question_options')->where('id', $option->id)->update([
            'image_path' => $image->path,
            'image_mime' => $image->mime,
            'image_size_bytes' => $image->size_bytes,
            'image_sha256' => $image->sha256,
            'is_correct' => false,
        ]);
        $this->artisan('trivia:audit-content')
            ->expectsOutputToContain('Select exactly one correct option')
            ->expectsOutputToContain('Shared media path')
            ->assertFailed();
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
    }

    public function test_publication_rejects_same_size_corruption(): void
    {
        $event = $this->mediaEvent();
        $image = $event->questions()->sole()->images->first();
        $disk = Storage::disk(QuestionMedia::DISK);
        $original = $disk->get($image->path);
        $disk->put($image->path, str_repeat('x', $image->size_bytes));
        $this->patch(route('events.publication.change', $event), ['action' => 'publish'])->assertSessionHasErrors('publication');
        $this->assertSame(EventState::Draft, $event->fresh()->state);
        $disk->put($image->path, $original);
        $this->patch(route('events.publication.change', $event), ['action' => 'publish'])->assertRedirect();
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
    }

    public function test_review_displays_invalid_persisted_mode_instead_of_crashing(): void
    {
        $event = $this->mediaEvent();
        DB::table('trivia_events')->where('id', $event->id)->update(['visibility' => 'invalid']);
        $this->get(route('events.publication.review', $event))
            ->assertOk()->assertSee('Event visibility or gameplay mode is invalid');
        $this->patch(route('events.publication.change', $event), ['action' => 'publish'])->assertSessionHasErrors('publication');
    }
}
