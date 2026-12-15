<?php

namespace App\Domain\Identity;

use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueApiToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class CatalogueApiTokens
{
    public const SCOPES = [
        'catalogue:read' => 'Read accessible catalogue questions, categories and question types',
        'catalogue:write' => 'Create and revise private questions, upload graphics and submit your questions for global review',
        'imports:read' => 'Read your import batches, staged items and validation results',
        'imports:write' => 'Submit content for import and manage your staged items',
        'statistics:read' => 'Read question statistics your account is authorized to see',
        'reviews:request' => 'Request AI review and read your review requests',
    ];

    public function issue(User $actor, array $attributes, #[SensitiveParameter] ?string $currentPassword = null): IssuedCatalogueApiToken
    {
        $data = Validator::make($attributes + [
            'submission_id' => (string) Str::uuid7(),
            'expires_in_days' => 90,
            'requests_per_minute' => max(1, min(120, (int) config('catalogue-api.default_requests_per_minute', 60))),
        ], [
            'name' => ['required', 'string', 'max:80'],
            'scopes' => ['required', 'array', 'min:1', 'max:6'],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::SCOPES))],
            'submission_id' => ['required', 'uuid'],
            'expires_in_days' => ['required', 'integer', 'min:1', 'max:365'],
            'requests_per_minute' => ['required', 'integer', 'min:1', 'max:120'],
        ])->validate();

        return DB::transaction(function () use ($actor, $data, $currentPassword): IssuedCatalogueApiToken {
            // Serialize issuance with account credential changes and the active-token limit.
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(QuestionCatalogue::canBrowse($actor), 403);
            if ($currentPassword !== null && ! Hash::check($currentPassword, $actor->password)) {
                throw ValidationException::withMessages(['current_password' => 'The password is incorrect.']);
            }
            abort_if(CatalogueApiToken::query()->where('user_id', $actor->id)
                ->where('submission_id', $data['submission_id'])->exists(), 409,
                'This credential was already created. Its secret can only be displayed once. Open your credential list to revoke it and create a replacement.');

            if (CatalogueApiToken::query()->where('user_id', $actor->id)->whereNull('revoked_at')
                ->where('expires_at', '>', now())->count() >= 10) {
                throw ValidationException::withMessages(['name' => 'You already have 10 active credentials. Revoke one before creating another.']);
            }

            $token = new CatalogueApiToken;
            $token->id = (string) Str::uuid7();
            $plaintext = 'oqcat_'.$token->id.'_'.bin2hex(random_bytes(32));
            $token->user_id = $actor->id;
            $token->name = trim($data['name']);
            $token->token_hash = hash('sha256', $plaintext);
            $token->submission_id = $data['submission_id'];
            $token->scopes = array_values($data['scopes']);
            $token->requests_per_minute = $data['requests_per_minute'];
            $token->expires_at = now()->addDays((int) $data['expires_in_days']);
            $token->save();
            AuditLog::record('catalogue.api_token.issued', $actor, subject: $actor);

            return new IssuedCatalogueApiToken($token, $plaintext);
        }, 3);
    }

    public function authenticate(#[SensitiveParameter] string $plaintext): ?CatalogueApiToken
    {
        if (! preg_match('/\Aoqcat_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})_([0-9a-f]{64})\z/', $plaintext, $matches)) {
            return null;
        }

        $token = CatalogueApiToken::query()->with('user')->find($matches[1]);
        if ($token === null || ! hash_equals($token->token_hash, hash('sha256', $plaintext))
            || ! $token->isActive() || $token->user === null) {
            return null;
        }

        return $token;
    }

    public function revoke(User $actor, CatalogueApiToken $token): void
    {
        DB::transaction(function () use ($actor, $token): void {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $token = CatalogueApiToken::query()->where('user_id', $actor->id)->lockForUpdate()->findOrFail($token->id);
            if ($token->revoked_at === null) {
                $token->revoked_at = now();
                $token->save();
                AuditLog::record('catalogue.api_token.revoked', $actor, subject: $actor);
            }
        }, 3);
    }

    public function revokeAll(User $actor): void
    {
        // Account recovery still works during deployments from a schema predating API credentials.
        if (! Schema::hasTable('catalogue_api_tokens')) {
            return;
        }
        DB::transaction(function () use ($actor): void {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $changed = CatalogueApiToken::query()->where('user_id', $actor->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            if ($changed > 0) {
                AuditLog::record('catalogue.api_token.revoked_all', $actor, subject: $actor);
            }
        }, 3);
    }
}
