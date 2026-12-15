<?php

namespace App\Http\Controllers;

use App\Domain\Identity\AccountRules;
use App\Domain\Identity\AuditLog;
use App\Domain\Identity\CatalogueApiTokens;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function register(Request $request): RedirectResponse
    {
        $request->merge(['email' => AccountRules::email($request->string('email')->toString())]);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'timezone' => ['required', 'string', 'timezone'],
            'password' => AccountRules::password(),
        ]);

        $user = DB::transaction(function () use ($input): User {
            $user = User::create($input);
            AuditLog::record('account.registered', $user, subject: $user);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();
        event(new Registered($user));

        return redirect()->route('verification.notice');
    }

    public function login(Request $request): RedirectResponse
    {
        $request->merge(['email' => AccountRules::email($request->string('email')->toString())]);
        $input = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        if (! Auth::attempt($input, $request->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'The supplied credentials are incorrect.']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    public function verify(EmailVerificationRequest $request): RedirectResponse
    {
        $request->fulfill();

        return redirect()->intended(route('dashboard'))->with('status', 'Email address verified.');
    }

    public function resendVerification(Request $request): RedirectResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return redirect()->route('verification.notice')->with('status', 'If verification is needed, a new link has been sent.');
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $request->merge(['email' => AccountRules::email($request->string('email')->toString())]);
        $input = $request->validate(['email' => ['required', 'email', 'max:255']]);
        Password::sendResetLink($input);

        return back()->with('status', 'If an account exists for that address, a password reset link has been sent.');
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $request->merge(['email' => AccountRules::email($request->string('email')->toString())]);
        $input = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => AccountRules::password(),
        ]);

        $status = Password::reset($input + ['password_confirmation' => $request->input('password_confirmation')], function (User $user, string $password): void {
            DB::transaction(function () use ($user, $password): void {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                app(CatalogueApiTokens::class)->revokeAll($user);
                AuditLog::record('account.password_reset', $user, subject: $user);
            });
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'The reset link is invalid or has expired.']);
        }

        return redirect()->route('login')->with('status', 'Password reset. Sign in with your new password.');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->merge(['email' => AccountRules::email($request->string('email')->toString())]);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => ['required', 'current_password'],
        ]);

        $emailChanged = $user->email !== $input['email'];
        DB::transaction(function () use ($user, $input, $emailChanged): void {
            $previousEmail = $user->email;
            $user->fill(['name' => $input['name'], 'email' => $input['email']]);
            if ($emailChanged) {
                $user->forceFill(['email_verified_at' => null]);
                DB::table('password_reset_tokens')->where('email', $previousEmail)->delete();
            }
            $user->save();
            if ($emailChanged) {
                app(CatalogueApiTokens::class)->revokeAll($user);
            }
            AuditLog::record('account.profile_updated', $user, subject: $user);
        });

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();

            return redirect()->route('verification.notice')->with('status', 'Verify your new email address.');
        }

        return back()->with('status', 'Profile updated.');
    }

    public function updateTimezone(Request $request): RedirectResponse
    {
        $timezone = $request->validate(['timezone' => ['required', 'string', 'timezone']])['timezone'];
        $user = $request->user();
        if ($user === null) {
            $request->session()->put('viewer_timezone', $timezone);
        } else {
            DB::transaction(function () use ($user, $timezone): void {
                $user->timezone = $timezone;
                $user->save();
                AuditLog::record('account.timezone_updated', $user, subject: $user);
            });
        }

        $destination = $request->session()->pull('timezone.return_to') ?? route($user === null ? 'participants.index' : 'dashboard');

        return redirect($destination)->with('status', 'Time zone saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => AccountRules::password(),
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $input): void {
            $user->forceFill(['password' => $input['password'], 'remember_token' => Str::random(60)])->save();
            app(CatalogueApiTokens::class)->revokeAll($user);
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            AuditLog::record('account.password_changed', $user, subject: $user);
        });

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Password changed. Please sign in again.');
    }
}
