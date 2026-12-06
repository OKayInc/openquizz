<?php

namespace App\Domain\Identity;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class InvitationRecipients
{
    public const MAX_RECIPIENTS = 100;

    /** @return list<string> */
    public static function parse(mixed $input): array
    {
        Validator::make(['email' => $input], ['email' => ['required', 'string', 'max:32768']])->validate();

        // Preserve single addresses with a quoted local part containing a separator.
        $single = AccountRules::email($input);
        if (Validator::make(['email' => $single], ['email' => ['email', 'max:255']])->passes()) {
            return [$single];
        }

        $parts = preg_split('/[,;\r\n]+/', $input, -1, PREG_SPLIT_NO_EMPTY);
        $addresses = array_map(AccountRules::email(...), $parts);
        $addresses = array_values(array_unique(array_filter($addresses, fn (string $address): bool => $address !== '')));
        if ($addresses === [] || count($addresses) > self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages([
                'email' => 'Enter between 1 and '.self::MAX_RECIPIENTS.' email addresses.',
            ]);
        }

        $errors = [];
        foreach ($addresses as $address) {
            if (Validator::make(['email' => $address], ['email' => ['email', 'max:255']])->fails()) {
                $errors[] = 'Invalid email address "'.$address.'".';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['email' => $errors]);
        }

        return $addresses;
    }
}
