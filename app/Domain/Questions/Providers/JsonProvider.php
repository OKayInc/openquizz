<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Http\UploadedFile;
use JsonException;

final class JsonProvider extends AbstractFileProvider
{
    public function id(): string
    {
        return 'json';
    }

    public function name(): string
    {
        return 'JSON';
    }

    public function extensions(): array
    {
        return ['json'];
    }

    public function parse(UploadedFile $file, int $maxRows = 500, int $maxFileKiB = 2048): array
    {
        try {
            $data = json_decode($this->textFile($file, $maxFileKiB), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->fail('The file must contain valid UTF-8 JSON with a nesting depth below 32.');
        }
        if (is_array($data) && array_keys($data) === ['questions']) {
            $data = $data['questions'];
        }
        if (! is_array($data) || ! array_is_list($data) || $data === [] || count($data) > $this->rowLimit($maxRows)) {
            $this->fail('Provide a JSON question list or a {"questions": [...]} object with 1 to '.$this->rowLimit($maxRows).' rows.');
        }
        foreach ($data as $row) {
            if (! is_array($row) || array_is_list($row)) {
                $this->fail('Each JSON question must be an object with named fields.');
            }
        }

        return $data;
    }

    public function template(): array
    {
        $row = FileQuestionSchema::normalize(FileQuestionSchema::templateRow());

        return [
            'filename' => 'catalogue-questions.json',
            'content_type' => 'application/json',
            'contents' => json_encode(['questions' => [$row]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
        ];
    }
}
