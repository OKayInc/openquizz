<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Http\Middleware\AuthenticateCatalogueApi;
use App\Http\Middleware\CatalogueApiResponse;
use App\Http\Middleware\RequireCatalogueApiScope;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CatalogueApiTransactionTest extends TestCase
{
    use RefreshDatabase;

    private const MIDDLEWARE = [
        CatalogueApiResponse::class,
        AuthenticateCatalogueApi::class,
        RequireCatalogueApiScope::class.':catalogue:write',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $connection = DB::connection();
        $this->assertSame(1, $connection->transactionLevel());
        // Exercise the production retry boundary without RefreshDatabase's outer wrapper.
        // A fresh schema must replace committed fixtures next time, including after a failure.
        RefreshDatabaseState::$migrated = false;
        $connection->commit();
        $this->withExceptionHandling();
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } finally {
            RefreshDatabaseState::$migrated = false;
            parent::tearDown();
        }
    }

    public function test_a_rendered_nested_concurrency_failure_retries_the_entire_authorized_http_mutation(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $attempts = 0;
        Route::middleware(self::MIDDLEWARE)->post('/api/transaction-fixture/retry', function () use (&$attempts) {
            $attempts++;

            return DB::transaction(function () use ($attempts) {
                $created = User::factory()->create(['email' => 'retry-attempt-'.$attempts.'@example.invalid']);
                if ($attempts === 1) {
                    throw new DeadlockException('Record has changed since last read in table transaction_fixture; try restarting transaction');
                }

                return response()->json(['data' => ['attempt' => $attempts, 'id' => $created->id]], 201);
            }, 3);
        });
        $owner = User::factory()->create(['can_create_events' => true]);
        $token = app(CatalogueApiTokens::class)->issue($owner, ['name' => 'Atomic HTTP writes', 'scopes' => ['catalogue:write']]);

        $this->withToken($token->plainTextToken)->postJson('/api/transaction-fixture/retry')
            ->assertCreated()->assertJsonPath('data.attempt', 2);

        $this->assertSame(2, $attempts);
        $this->assertDatabaseMissing('users', ['email' => 'retry-attempt-1@example.invalid']);
        $this->assertDatabaseHas('users', ['email' => 'retry-attempt-2@example.invalid']);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('catalogue_api_activities', 1);
        $this->assertDatabaseHas('catalogue_api_activities', ['status' => 201]);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_rendered_validation_failure_rolls_back_mutations_and_keeps_the_api_error_response(): void
    {
        Route::middleware(self::MIDDLEWARE)->post('/api/transaction-fixture/validation', function (Request $request): never {
            DB::table('users')->where('id', $request->user()->id)->update(['name' => 'Must be rolled back']);
            throw ValidationException::withMessages(['prompt' => 'Correct this question before saving.']);
        });
        $owner = User::factory()->create(['can_create_events' => true, 'name' => 'Original name']);
        $token = app(CatalogueApiTokens::class)->issue($owner, ['name' => 'Atomic HTTP writes', 'scopes' => ['catalogue:write']]);

        $this->withToken($token->plainTextToken)->postJson('/api/transaction-fixture/validation')
            ->assertUnprocessable()->assertJsonPath('errors.prompt.0', 'Correct this question before saving.')
            ->assertHeader('X-RateLimit-Limit', '60');

        $this->assertSame('Original name', $owner->fresh()->name);
        $this->assertDatabaseHas('catalogue_api_activities', ['status' => 422]);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_an_explicit_error_response_rolls_back_without_losing_its_status_message_or_headers(): void
    {
        Route::middleware(self::MIDDLEWARE)->post('/api/transaction-fixture/conflict', function (Request $request) {
            DB::table('users')->where('id', $request->user()->id)->update(['name' => 'Must also be rolled back']);

            return response()->json(['message' => 'This revision conflicts with the saved question.'], 409, ['Retry-After' => '7']);
        });
        $owner = User::factory()->create(['can_create_events' => true, 'name' => 'Original name']);
        $token = app(CatalogueApiTokens::class)->issue($owner, ['name' => 'Atomic HTTP writes', 'scopes' => ['catalogue:write']]);

        $this->withToken($token->plainTextToken)->postJson('/api/transaction-fixture/conflict')
            ->assertConflict()->assertJsonPath('message', 'This revision conflicts with the saved question.')
            ->assertHeader('Retry-After', '7')->assertHeader('X-RateLimit-Limit', '60');

        $this->assertSame('Original name', $owner->fresh()->name);
        $this->assertDatabaseHas('catalogue_api_activities', ['status' => 409]);
        $this->assertSame(0, DB::transactionLevel());
    }
}
