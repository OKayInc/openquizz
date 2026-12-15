<?php

namespace Tests\Feature;

use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ManualCatalogueMediaTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(QuestionMedia::DISK);
        $this->author = User::factory()->create(['can_create_events' => true]);
        $this->actingAs($this->author);
    }

    private function png(string $colour = "\xff\x00\x00"): UploadedFile
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\x00".$colour)).$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('question.png', $png);
    }

    private function form(array $overrides = []): array
    {
        return array_replace([
            'submission_key' => (string) Str::uuid7(),
            'prompt' => 'Which image is the correct answer?',
            'answer_type' => 'multiple_choice', 'options' => [null, 'Text only', 'A labelled image'],
            'correct_option' => 0, 'access' => 'free', 'source' => 'Original graphics', 'licence' => 'Free reuse',
            'question_images' => [$this->png(), $this->png("\x00\xff\x00")],
            'option_images' => [0 => $this->png(), 2 => $this->png("\x00\x00\xff")],
        ], $overrides);
    }

    private function save(array $overrides = []): CatalogueVersion
    {
        $response = $this->post(route('catalogue.questions.store'), $this->form($overrides))
            ->assertSessionHasNoErrors()->assertRedirect();

        return CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
    }

    private function revision(CatalogueVersion $version, array $overrides = []): array
    {
        return $this->form([
            'fingerprint' => ManageCatalogue::fingerprint($version->fresh()),
            'question_images' => [], 'option_images' => [],
            'prompt_image_ids' => $version->media->where('kind', 'prompt')->pluck('id')->all(),
            'option_media_ids' => $version->media->where('kind', 'option')->mapWithKeys(fn ($image) => [$image->position - 1 => $image->id])->all(),
            'prompt_images_present' => 1, 'option_media_present' => 1,
            ...$overrides,
        ]);
    }

    public function test_images_are_private_and_cannot_be_requested_through_another_version(): void
    {
        $version = $this->save();
        $this->assertCount(4, $version->media);
        $this->assertNull($version->snapshot['options'][0]['label']);
        $this->assertTrue($version->snapshot['options'][0]['is_correct']);
        $image = $version->media->first();
        $this->get(route('catalogue.media', [$version, $image]))->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $other = $this->save();
        $this->get(route('catalogue.media', [$other, $image]))->assertNotFound();
        $this->actingAs(User::factory()->owner()->create())->get(route('catalogue.media', [$version, $image]))->assertNotFound();
        $this->actingAs(User::factory()->create(['can_create_events' => true]))->get(route('catalogue.media', [$version, $image]))->assertNotFound();
        $this->assertArrayNotHasKey('path', $image->toArray());
    }

    public function test_revision_reorders_and_copies_images_without_mutating_old_media(): void
    {
        $first = $this->save();
        $before = $first->media;
        $prompt = $before->where('kind', 'prompt')->values();
        $data = $this->revision($first, [
            'prompt_image_ids' => [$prompt[1]->id, $prompt[0]->id],
            'option_images' => [0 => $this->png("\xff\xff\x00")],
            'remove_option_images' => [2 => 1],
        ]);
        $response = $this->put(route('catalogue.questions.update', $first), $data)->assertSessionHasNoErrors()->assertRedirect();
        $second = CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
        $newPrompt = $second->media->where('kind', 'prompt')->values();
        $this->assertSame([$prompt[1]->sha256, $prompt[0]->sha256], $newPrompt->pluck('sha256')->all());
        $this->assertSame([1, 2], $newPrompt->pluck('position')->all());
        $this->assertCount(1, $second->media->where('kind', 'option'));
        $this->assertNotSame($before->where('kind', 'option')->first()->sha256, $second->media->where('kind', 'option')->first()->sha256);
        $this->assertSame([], array_intersect($before->pluck('path')->all(), $second->media->pluck('path')->all()));
        $this->assertSame($before->pluck('id')->all(), $first->fresh()->media->pluck('id')->all());
        Storage::disk(QuestionMedia::DISK)->assertExists($before->pluck('path')->all());
        $this->assertCount(7, Storage::disk(QuestionMedia::DISK)->allFiles());
    }

    public function test_omitted_retention_fields_and_media_from_another_version_are_rejected(): void
    {
        $version = $this->save();
        $foreign = $this->save();
        $data = $this->revision($version);
        unset($data['prompt_image_ids'], $data['prompt_images_present']);
        $this->put(route('catalogue.questions.update', $version), $data)->assertSessionHasErrors('prompt_image_ids');
        $data = $this->revision($version);
        unset($data['option_media_ids'], $data['option_media_present']);
        $this->put(route('catalogue.questions.update', $version), $data)->assertSessionHasErrors('option_media_ids');
        $this->put(route('catalogue.questions.update', $version), $this->revision($version, [
            'prompt_image_ids' => [$foreign->media->where('kind', 'prompt')->first()->id],
        ]))->assertSessionHasErrors('prompt_image_ids');
        $this->put(route('catalogue.questions.update', $version), $this->revision($version, [
            'option_media_ids' => [0 => $foreign->media->where('kind', 'option')->first()->id],
        ]))->assertSessionHasErrors('option_media_ids');
        $this->assertDatabaseCount('catalogue_versions', 2);
        $this->assertCount(8, Storage::disk(QuestionMedia::DISK)->allFiles());
    }

    public function test_format_change_and_prompt_removal_preserve_old_version_files(): void
    {
        $first = $this->save();
        $originalPaths = $first->media->pluck('path')->all();
        $response = $this->put(route('catalogue.questions.update', $first), $this->revision($first, [
            'answer_type' => 'text', 'exact_answer' => 'Red', 'prompt_image_ids' => '',
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $second = CatalogueVersion::findOrFail(basename($response->headers->get('Location')));
        $this->assertSame('text', $second->answer_type);
        $this->assertSame([], $second->snapshot['options']);
        $this->assertCount(0, $second->media);
        Storage::disk(QuestionMedia::DISK)->assertExists($originalPaths);
        $this->get(route('catalogue.show', $first))->assertOk();
    }

    public function test_invalid_uploads_and_too_many_retained_images_do_not_write_any_files(): void
    {
        $this->post(route('catalogue.questions.store'), $this->form([
            'question_images' => [UploadedFile::fake()->createWithContent('unsafe.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>')],
        ]))->assertSessionHasErrors('question_images.0');
        $this->post(route('catalogue.questions.store'), $this->form(['question_images' => [$this->png()->size(2049)]]))
            ->assertSessionHasErrors('question_images.0');
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertSame([], Storage::disk(QuestionMedia::DISK)->allFiles());
        $version = $this->save(['question_images' => array_map(fn () => $this->png(), range(1, 8))]);
        $before = Storage::disk(QuestionMedia::DISK)->allFiles();
        $this->put(route('catalogue.questions.update', $version), $this->revision($version, ['question_images' => [$this->png()]]))
            ->assertSessionHasErrors('question_images');
        $this->assertSame($before, Storage::disk(QuestionMedia::DISK)->allFiles());
        $this->assertDatabaseCount('catalogue_versions', 1);
    }

    public function test_duplicate_copies_media_once_and_keeps_originals_intact(): void
    {
        $original = $this->save();
        $data = ['submission_key' => (string) Str::uuid7()];
        $response = $this->post(route('catalogue.questions.duplicate', $original), $data)->assertSessionHasNoErrors()->assertRedirect();
        $copy = CatalogueVersion::query()->where('catalogue_item_id', '!=', $original->catalogue_item_id)->sole();
        $response->assertRedirect(route('catalogue.questions.edit', $copy));
        $this->assertCount(4, $copy->media);
        $this->assertSame([], array_intersect($original->media->pluck('path')->all(), $copy->media->pluck('path')->all()));
        $this->post(route('catalogue.questions.duplicate', $original), $data)->assertRedirect(route('catalogue.questions.edit', $copy));
        $this->assertCount(8, Storage::disk(QuestionMedia::DISK)->allFiles());
    }

    public function test_corrupt_media_rolls_back_all_items_and_new_files_in_a_bulk_duplicate(): void
    {
        $one = $this->save();
        $two = $this->save();
        Storage::disk(QuestionMedia::DISK)->put($two->media->last()->path, 'Corrupted image');
        $before = Storage::disk(QuestionMedia::DISK)->allFiles();
        $this->postJson(route('catalogue.bulk'), [
            'version_ids' => [$one->id, $two->id], 'action' => 'duplicate', 'submission_key' => (string) Str::uuid7(),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('catalogue_items', 2);
        $this->assertDatabaseCount('catalogue_versions', 2);
        $this->assertDatabaseCount('catalogue_media', 8);
        $this->assertSame($before, Storage::disk(QuestionMedia::DISK)->allFiles());
    }
}
