<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\LiveGame;
use App\Domain\Gameplay\PlayService;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\ManageQuestions;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Domain\Questions\ReuseQuestions;
use App\Domain\Scoring\CatalogueStatistics;
use App\Domain\Scoring\ResponseTimes;
use App\Models\CatalogueVersion;
use App\Models\LiveRound;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private TriviaEvent $event;

    private User $host;

    private CatalogueVersion $version;

    private TriviaQuestion $question;

    private LiveRound $round;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake(QuestionMedia::DISK);
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00.500000'));
        $this->event = TriviaEvent::factory()->create(['answer_mode' => 'direct'])->refresh();
        $this->host = $this->event->creator;
        $category = app(ManageQuestions::class)->saveCategory($this->host, $this->event, null, ['name' => 'Geography']);
        $this->question = app(ManageQuestions::class)->save($this->host, $this->event, null, [
            'prompt' => 'Capital of Canada?', 'answer_type' => 'text', 'exact_answer' => 'Ottawa',
            'question_category_id' => $category->id,
        ]);
        $this->version = $this->capture($this->question);
    }

    private function capture(TriviaQuestion $question, array $input = []): CatalogueVersion
    {
        return app(QuestionCatalogue::class)->save($this->host, $this->event, $question->id, $input + [
            'access' => 'free', 'category' => 'Geography', 'fingerprint' => CatalogueSnapshot::fingerprint($question->fresh()),
        ]);
    }

    private function player(?string $team = null): User
    {
        $user = User::factory()->create();
        $this->event->registrations()->make()->forceFill([
            'user_id' => $user->id, 'event_team_id' => $team, 'checked_in_at' => now(),
        ])->save();

        return $user;
    }

    private function open(): void
    {
        $this->event->forceFill(['state' => EventState::Scheduled])->save();
        $this->command('start');
        $this->command('open');
        $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
    }

    private function command(string $action): void
    {
        app(LiveGame::class)->command($this->host, $this->event, $action, in_array($action, ['close', 'reveal', 'void'], true) ? $this->round->id : null);
    }

    private function act(User $user, string $action, array $input = []): void
    {
        app(PlayService::class)->act($user, $this->event, $input + [
            'action' => $action, 'round_id' => $this->round->id, 'request_id' => (string) Str::uuid7(),
        ]);
    }

    private function stats(): array
    {
        return app(CatalogueStatistics::class)->forVersion($this->version);
    }

    public function test_completed_results_use_real_answer_times_final_corrections_and_frozen_categories(): void
    {
        [$a, $b, $c, $d] = [$this->player(), $this->player(), $this->player(), $this->player()];
        $this->open();
        $this->assertSame('Geography', $this->round->category_name);
        $this->assertSame($this->version->id, $this->round->catalogue_version_id);
        $this->actingAs($a)->getJson(route('game.state', $this->event))->assertOk()
            ->assertDontSee($this->version->id)->assertDontSee('Geography')->assertDontSee('Ottawa');
        $this->travel(1)->second();
        $this->act($a, 'submit', ['answer' => 'Ottawa']);
        $this->command('pause');
        $this->travel(20)->seconds();
        $this->command('resume');
        $this->travel(700)->milliseconds();
        $this->act($b, 'submit', ['answer' => 'Accepted on appeal']);
        $this->travel(3)->seconds();
        $this->act($c, 'submit', ['answer' => 'Toronto']);
        $this->command('close');
        $this->command('reveal');
        $this->assertNull($this->round->fresh()->deadline_at);
        $this->assertTrue($this->round->deadline_at->addSeconds(20)->eq($this->round->fresh()->answer_deadline_at));
        $this->act($this->host, 'correct', ['attempt_id' => $this->round->attempts()->where('user_id', $b->id)->sole()->id,
            'correct' => true, 'reason' => 'Appeal']);
        $this->assertSame(0, $this->stats()['appearances']);
        $this->actingAs($this->host)->get(route('events.statistics', $this->event))->assertNotFound();
        $this->command('complete');
        $stats = $this->stats();
        $this->assertSame(1, $stats['appearances']);
        $this->assertSame(4, $stats['exposures']);
        $this->assertSame(3, $stats['submissions']);
        $this->assertSame(66.67, $stats['accuracy']);
        $this->assertSame(33.33, $stats['wrong_percent']);
        $this->assertSame(25.0, $stats['unanswered_percent']);
        $this->assertSame(0, $stats['skipped']);
        $this->assertSame(1350.0, $stats['times']['correct']['mean']);
        $this->assertEquals(1350, $stats['times']['correct']['median']);
        $this->assertSame([1], $stats['times']['correct']['modes']);
        $this->assertSame(4700, $stats['times']['wrong']['min']);
        $this->assertNull($stats['difficulty']);
        $this->assertTrue(Str::isUuid(DB::table('round_exposures')->value('id'), 7));

        $this->actingAs($this->host)->get(route('catalogue.show', $this->version))->assertOk()
            ->assertSee('1.350')->assertSee('4.700')->assertSee('66.67%')->assertDontSee($a->name)->assertDontSee('Accepted on appeal');
        $this->get(route('events.statistics', $this->event))->assertOk()->assertSee('Geography')->assertSee('66.67%')->assertDontSee('Ottawa');
        $this->get(route('system.statistics'))->assertForbidden();
        $this->actingAs($d)->get(route('events.statistics', $this->event))->assertForbidden();
        $this->actingAs(TriviaEvent::factory()->create()->creator)->get(route('events.statistics', $this->event))->assertForbidden();
        $this->actingAs(User::factory()->owner()->create())->get(route('system.statistics'))->assertOk()
            ->assertSee('Geography')->assertDontSee($a->name)->assertDontSee('Ottawa');
    }

    public function test_teams_count_once_and_entries_past_the_cutoff_are_neither_wrong_nor_unanswered(): void
    {
        $this->event->forceFill(['participation_mode' => 'team', 'scoring_mode' => 'first'])->save();
        $teams = [];
        foreach (['Blue', 'Orange'] as $name) {
            $team = $this->event->teams()->make();
            $team->forceFill(['name' => $name, 'name_key' => $name, 'join_token' => Str::random(64)])->save();
            $teams[] = $team;
        }
        $first = $this->player($teams[0]->id);
        $this->player($teams[0]->id);
        $second = $this->player($teams[1]->id);
        $this->open();
        $this->act($first, 'submit', ['answer' => 'Ottawa']);
        $this->act($second, 'submit', ['answer' => 'Toronto']);
        $this->command('close');
        $this->command('reveal');
        $this->command('complete');
        $stats = $this->stats();
        $this->assertDatabaseCount('round_exposures', 3);
        $this->assertSame(2, $stats['exposures']);
        $this->assertSame(2, $stats['submissions']);
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, $stats['unanswered']);
        $this->assertSame(100.0, $stats['accuracy']);
        $this->assertSame(0, $stats['times']['correct']['min']);
        $this->assertNull($stats['times']['wrong']);
    }

    public function test_automatic_rating_needs_ten_judgements_and_never_rewrites_past_difficulty(): void
    {
        $players = array_map(fn () => $this->player(), range(1, 10));
        $this->open();
        foreach ($players as $index => $player) {
            $this->act($player, 'submit', ['answer' => $index < 7 ? 'Ottawa' : 'Toronto']);
        }
        $this->command('close');
        $this->command('reveal');
        $this->command('complete');
        $this->assertSame('easy', $this->stats()['automatic']);
        $this->assertNull($this->round->fresh()->difficulty);
        $draft = TriviaEvent::factory()->create(['created_by' => $this->host->id, 'answer_mode' => 'direct']);
        app(QuestionCatalogue::class)->import($this->host, $this->version, $draft->id);
        $this->event = $draft;
        $this->player();
        $this->open();
        $this->assertSame('easy', $this->round->difficulty);
        $this->command('close');
        $this->command('reveal');
        $this->command('complete');
        $this->assertSame(2, $this->stats()['appearances']);
        $this->assertSame('medium', $this->stats()['automatic']);
        $this->assertSame('easy', $this->round->fresh()->difficulty);
    }

    public function test_clock_edits_and_duplicates_keep_version_while_content_changes_detach(): void
    {
        $manager = app(ManageQuestions::class);
        $input = ['prompt' => 'Capital of Canada?', 'answer_type' => 'text', 'exact_answer' => 'Ottawa',
            'alternative_answers' => '', 'time_limit_seconds' => 12];
        $updated = $manager->save($this->host, $this->event, $this->question->id, $input);
        $this->assertSame($this->version->id, $updated->catalogue_version_id);
        app(ReuseQuestions::class)->copy($this->host, $this->event, [
            'destination_event_id' => $this->event->id, 'question_ids' => [$updated->id],
        ]);
        $duplicate = $this->event->questions()->whereKeyNot($updated->id)->sole();
        $this->assertSame($this->version->id, $duplicate->catalogue_version_id);
        $manager->save($this->host, $this->event, $duplicate->id, ['exact_answer' => 'Other'] + $input);
        $this->assertNull($duplicate->fresh()->catalogue_version_id);
        $new = $this->capture($duplicate, ['previous_id' => $this->version->id, 'difficulty' => 'hard']);
        $this->assertSame(2, $new->revision);
        $this->assertSame('Ottawa', $this->version->fresh()->snapshot['exact_answer']);
        $this->assertSame('hard', app(CatalogueStatistics::class)->forVersion($new)['difficulty']);
        $this->assertNull($this->stats()['difficulty']);
    }

    public function test_measured_content_includes_choice_order_correctness_and_images_and_files_are_audited(): void
    {
        $manager = app(ManageQuestions::class);
        $png = UploadedFile::fake()->createWithContent('quiz.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAXcAAAAASUVORK5CYII='));
        $input = ['prompt' => 'Select one', 'answer_type' => 'multiple_choice', 'options' => ['One', 'Two'], 'correct_option' => 0];
        $question = $manager->save($this->host, $this->event, null, $input + ['question_images' => [$png]]);
        $version = $this->capture($question);
        $this->artisan('trivia:audit-content')->expectsOutput('Media references: 2; unreferenced files: 0.')->assertSuccessful();
        $manager->save($this->host, $this->event, $question->id, $input);
        $this->assertSame($version->id, $question->fresh()->catalogue_version_id);
        $manager->save($this->host, $this->event, $question->id, ['correct_option' => 1] + $input);
        $this->assertNull($question->fresh()->catalogue_version_id);
        $this->capture($question);
        $manager->deleteImage($this->host, $this->event, $question->id, $question->images()->sole()->id);
        $this->assertNull($question->fresh()->catalogue_version_id);
        $this->artisan('trivia:purge-users')->expectsConfirmation('Permanently delete every listed record?', 'yes')->assertSuccessful();
        $this->assertDatabaseCount('catalogue_media', 0);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('catalogue_items', 0);
        $this->assertEmpty(Storage::disk(QuestionMedia::DISK)->allFiles());
    }

    public function test_bucket_modes_keep_zero_and_ties_and_ignore_missing_samples(): void
    {
        $this->assertNull(ResponseTimes::summarize([null]));
        $this->assertSame([0, 3], ResponseTimes::summarize([null, 0, 999, 3000, 3100, 4200])['modes']);
        $this->assertSame([], ResponseTimes::summarize([0, 1000])['modes']);
    }
}
