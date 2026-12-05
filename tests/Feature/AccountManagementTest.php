<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class AccountManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_cannot_grant_privileges_and_requires_verification(): void
    {
        Notification::fake();
        $this->post('/register', [
            'name' => 'Player',
            'email' => 'PLAYER@example.test',
            'timezone' => 'America/Toronto',
            'password' => 'a-long-password',
            'password_confirmation' => 'a-long-password',
            'is_system_owner' => true,
            'can_create_events' => true,
        ])->assertRedirect(route('verification.notice'));
        $user = User::where('email', 'player@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('America/Toronto', $user->timezone);
        $this->assertFalse($user->is_system_owner);
        $this->assertFalse($user->can_create_events);
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->get('/dashboard')->assertRedirect(route('verification.notice'));
        $this->get(URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]))->assertRedirect(route('dashboard'));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_registration_requires_a_valid_timezone(): void
    {
        $credentials = [
            'name' => 'Player',
            'email' => 'player@example.test',
            'password' => 'a-long-password',
            'password_confirmation' => 'a-long-password',
        ];
        $this->post(route('register.store'), $credentials)->assertSessionHasErrors('timezone');
        $this->post(route('register.store'), $credentials + ['timezone' => 'Unknown/Zone'])->assertSessionHasErrors('timezone');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_account_must_set_its_own_timezone_then_can_resume_the_original_page(): void
    {
        $this->withoutVite();
        $user = User::factory()->create(['timezone' => null]);
        $this->withSession(['viewer_timezone' => 'America/Vancouver'])->actingAs($user)
            ->get(route('participants.index'))->assertRedirect(route('timezone.edit'));
        $this->get(route('timezone.edit'))->assertOk()->assertSee('America/Toronto');
        $this->put(route('timezone.update'), ['timezone' => 'Unknown/Zone'])->assertSessionHasErrors('timezone');
        $this->assertNull($user->fresh()->timezone);
        $this->put(route('timezone.update'), ['timezone' => 'America/Toronto'])->assertRedirect(route('participants.index'));
        $this->assertSame('America/Toronto', $user->fresh()->timezone);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_timezone_onboarding_never_replays_a_blocked_mutation(): void
    {
        $user = User::factory()->create(['timezone' => null, 'can_create_events' => true]);
        $this->actingAs($user)->post(route('events.store'), ['name' => 'Unsaved event'])->assertRedirect(route('timezone.edit'));
        $this->put(route('timezone.update'), ['timezone' => 'UTC'])->assertRedirect(route('dashboard'));
        $this->assertDatabaseMissing('trivia_events', ['name' => 'Unsaved event']);
    }

    public function test_login_and_logout(): void
    {
        $user = User::factory()->create(['email' => 'player@example.test']);
        $this->post('/login', ['email' => $user->email, 'password' => 'incorrect'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->post('/logout')->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_password_reset_uses_the_broker_and_replaces_password(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->post('/reset-password', [
                'email' => $user->email,
                'token' => $notification->token,
                'password' => 'new-long-password',
                'password_confirmation' => 'new-long-password',
            ])->assertRedirect(route('login'));

            return true;
        });
        $this->assertTrue(Hash::check('new-long-password', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_profile_changes_require_password_and_email_reverification(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $input = ['name' => 'Updated', 'email' => 'new@example.test', 'current_password' => 'wrong'];
        $this->actingAs($user)->patch('/account', $input)->assertSessionHasErrors('current_password');
        $input['current_password'] = 'password';
        $this->patch('/account', $input)->assertRedirect(route('verification.notice'));
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertSame('new@example.test', $user->fresh()->email);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_owner_provisioning_requires_verified_account(): void
    {
        $user = User::factory()->unverified()->create();
        $this->artisan('trivia:make-owner', ['email' => $user->email])->assertFailed();
        $user->markEmailAsVerified();
        $this->artisan('trivia:make-owner', ['email' => $user->email])->assertSuccessful();
        $this->artisan('trivia:make-owner', ['email' => $user->email])->assertSuccessful();
        $this->assertTrue($user->fresh()->is_system_owner);
        $this->assertDatabaseCount('audit_entries', 1);
    }
}
