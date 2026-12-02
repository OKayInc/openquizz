<?php

namespace App\Http\Controllers;

use App\Domain\Identity\AuditLog;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SystemUserController extends Controller
{
    public function index(): View
    {
        return view('identity.system-users', ['users' => User::orderBy('id')->paginate(30)]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $input = $request->validate(['can_create_events' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $user, $input): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $user->forceFill(['can_create_events' => $input['can_create_events']])->save();
            AuditLog::record('system.creation_eligibility_changed', $request->user(), subject: $user);
        });

        return back()->with('status', 'Event creation eligibility updated.');
    }
}
