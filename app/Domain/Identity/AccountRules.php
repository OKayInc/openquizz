<?php

namespace App\Domain\Identity;

use Closure;
use Illuminate\Support\Str;

final class AccountRules
{
    public static function email(string $email): string
    {
        return Str::lower(trim($email));
    }

    public static function password(): array
    {
        return [
            'required',
            'string',
            'min:12',
            'max:72',
            'confirmed',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 72) {
                    $fail('The password must not exceed 72 bytes.');
                }
            },
        ];
    }
}
