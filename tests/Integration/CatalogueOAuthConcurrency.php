<?php

namespace Tests\Integration;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Identity\CatalogueOAuth;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueOAuthGrant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Runs only inside the disposable, explicitly opted-in MariaDbConcurrencyTest. */
trait CatalogueOAuthConcurrency
{
    public function test_oauth_authority_reads_observe_committed_revocation_after_a_repeatable_read_snapshot(): void
    {
        config(['app.url' => 'https://quiz.example.test']);
        config()->set('database.connections.oauth_revoke', config('database.connections.mariadb'));
        $other = DB::connection('oauth_revoke');
        foreach (['catalogue_api_tokens', 'catalogue_oauth_grants', 'catalogue_oauth_clients'] as $table) {
            $owner = User::factory()->owner()->create();
            $author = User::factory()->create(['can_create_events' => true]);
            $oauth = app(CatalogueOAuth::class);
            $registered = $oauth->createClient($owner, [
                'name' => 'Concurrency fixture', 'submission_id' => (string) Str::uuid7(),
                'redirect_uris' => ['https://chat.example.test/callback'], 'scopes' => ['generation:write'],
            ], 'password');
            $verifier = Str::random(64);
            $code = $oauth->approve($author, [
                'response_type' => 'code', 'client_id' => $registered['client']->id, 'redirect_uri' => 'https://chat.example.test/callback',
                'resource' => CatalogueOAuth::resource(), 'scope' => 'generation:write', 'state' => Str::random(40),
                'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            ]);
            $oauth->exchange($registered['client'], ['grant_type' => 'authorization_code', 'code' => $code,
                'code_verifier' => $verifier, 'redirect_uri' => 'https://chat.example.test/callback', 'resource' => CatalogueOAuth::resource()]);
            $token = CatalogueApiToken::query()->where('user_id', $author->id)->sole();
            $grant = CatalogueOAuthGrant::query()->findOrFail($token->oauth_grant_id);
            $id = match ($table) {
                'catalogue_api_tokens' => $token->id,
                'catalogue_oauth_grants' => $grant->id,
                'catalogue_oauth_clients' => $registered['client']->id,
            };
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $attempt = 0;
            // MariaDB 11.8 snapshot isolation can reject a locking read with error 1020.
            // Match the bounded outer transaction retries used by mutations and generation work.
            DB::transaction(function () use ($other, $table, $id, $token, &$attempt): void {
                if (++$attempt === 1) {
                    $this->assertNull(DB::table($table)->where('id', $id)->value('revoked_at'));
                    // Commit once on another connection, outside the transaction's retried write set.
                    $other->table($table)->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
                    $this->assertNull(DB::table($table)->where('id', $id)->value('revoked_at'), 'The fixture must actually retain its old RR snapshot.');
                } else {
                    $this->assertNotNull(DB::table($table)->where('id', $id)->value('revoked_at'), 'A transaction retry must get a fresh snapshot.');
                }

                $this->assertFalse(app(CatalogueApiTokens::class)->permitsWork($token, 'generation:write'), $table);
                // Rotated access tokens may continue accepted schedules; revoked grants or clients may not.
                $this->assertSame($table === 'catalogue_api_tokens', app(CatalogueApiTokens::class)->permitsContinuedWork($token, 'generation:write'), $table);
            }, 3);
        }
        DB::purge('oauth_revoke');
    }
}
