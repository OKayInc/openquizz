<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireUserTimezone
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || $user->timezone !== null) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Choose your local time zone in your account before continuing.'], 403);
        }

        if ($request->isMethod('GET')) {
            // Generate the path from the matched route. Never accept a return URL from input.
            $path = route($request->route()->getName(), $request->route()->parameters(), false);
            $query = $request->getQueryString();
            $request->session()->put('timezone.return_to', $query === null ? $path : $path.'?'.$query);
        } else {
            $request->session()->forget('timezone.return_to');
        }

        return redirect()->route('timezone.edit');
    }
}
