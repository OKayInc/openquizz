<?php

namespace App\Domain\Questions\Providers;

use Illuminate\Http\UploadedFile;

final class CsvProvider extends AbstractFileProvider
{
    public function id(): string
    {
        return 'csv';
    }

    public function name(): string
    {
        return 'CSV';
    }

    public function extensions(): array
    {
        return ['csv'];
    }

    public function parse(UploadedFile $file, int $maxRows = 500, int $maxFileKiB = 2048): array
    {
        $contents = $this->textFile($file, $maxFileKiB);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $contents);
        rewind($stream);
        try {
            $headers = fgetcsv($stream, 0, ',', '"', '');
            if ($headers === false) {
                $this->fail('The CSV file needs a header row.');
            }
            $headers = FileQuestionSchema::headers($headers);
            $rows = [];
            while (($values = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if (array_filter($values, fn (mixed $value): bool => $value !== null && trim((string) $value) !== '') === []) {
                    continue;
                }
                if (count($values) !== count($headers)) {
                    $this->fail('Every CSV row must have the same number of columns as the header.');
                }
                if (count($rows) >= $this->rowLimit($maxRows)) {
                    $this->fail('The file exceeds the configured question limit of '.$this->rowLimit($maxRows).'.');
                }
                $rows[] = array_combine($headers, $values);
            }
            if ($rows === []) {
                $this->fail('The file contains no question rows.');
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    public function template(): array
    {
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, FileQuestionSchema::TEMPLATE_FIELDS, ',', '"', '');
        $row = FileQuestionSchema::templateRow();
        fputcsv($stream, array_map(fn (string $field): mixed => $row[$field] ?? '', FileQuestionSchema::TEMPLATE_FIELDS), ',', '"', '');
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return ['filename' => 'catalogue-questions.csv', 'content_type' => 'text/csv; charset=UTF-8', 'contents' => $contents];
    }
}
