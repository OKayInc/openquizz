<?php

namespace App\Http\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Explicit input contracts keep integration data out of authority-bearing fields. */
final class CatalogueApiRequest
{
    public static function input(Request $request, array $fields): array
    {
        $input = $request->all();
        $unknown = array_diff(array_keys($input), $fields);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, 'This field is not accepted by this endpoint.'));
        }

        return $input;
    }

    public static function submission(Request $request): string
    {
        $data = Validator::make(['idempotency_key' => $request->header('Idempotency-Key')], [
            'idempotency_key' => ['required', 'uuid'],
        ], ['idempotency_key.required' => 'Send a UUID in the Idempotency-Key header.'])->validate();
        $key = strtolower($data['idempotency_key']);
        $input = $request->all();
        if (array_key_exists('submission_key', $input)
            && (! is_string($input['submission_key']) || strtolower($input['submission_key']) !== $key)) {
            throw ValidationException::withMessages(['submission_key' => 'The submission key must match the Idempotency-Key header.']);
        }

        return $key;
    }
}
