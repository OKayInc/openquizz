<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Request;

final class ViewerTime
{
    public static function zone(Request $request): string
    {
        $user = $request->user();

        return $user === null ? $request->session()->get('viewer_timezone', 'UTC') : ($user->timezone ?? 'UTC');
    }

    public static function format(DateTimeInterface $instant, string $timezone, bool $seconds = false): string
    {
        $local = CarbonImmutable::instance($instant)->setTimezone($timezone);

        return $local->format($seconds ? 'Y-m-d H:i:s e' : 'Y-m-d H:i e').' (UTC'.$local->format('P').')';
    }
}
