<?php

namespace Tests\Unit\Providers;

use App\Domain\Questions\Providers\AbstractFileProvider;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\CsvProvider;
use App\Domain\Questions\Providers\FileCatalogueProvider;
use App\Domain\Questions\Providers\FileQuestionSchema;
use App\Domain\Questions\Providers\JsonProvider;
use App\Domain\Questions\Providers\XlsxProvider;
use App\Domain\Questions\QuestionContent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class FileProvidersTest extends TestCase
{
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function test_registered_file_templates_round_trip_and_leave_unknown_classification_blank(): void
    {
        $providers = app(CatalogueProviderRegistry::class)->all();
        $this->assertSame(['csv', 'json', 'xlsx', 'opentdb', 'openai', 'external_ai'], array_keys($providers));
        foreach ($providers as $provider) {
            if (! $provider instanceof FileCatalogueProvider) {
                continue;
            }
            $template = $provider->template();
            $rows = $provider->parse($this->upload($template['filename'], $template['contents']));
            $this->assertCount(1, $rows);
            $candidate = $provider->normalize($rows[0]);
            $this->assertSame('Which shape has three sides?', $candidate['prompt']);
            $this->assertSame(['Circle', 'Triangle', 'Square'], $candidate['options']);
            $this->assertSame(1, $candidate['correct_option']);
            $this->assertSame(['Families', 'Primary students'], $candidate['audience_tags']);
            $this->assertNull($candidate['country']);
            $this->assertNull($candidate['education_level']);
            $this->assertFalse($provider->requiresEnrichment());
        }
        Http::assertNothingSent();
    }

    public function test_csv_accepts_utf8_bom_quoted_commas_and_retains_original_values(): void
    {
        $provider = new CsvProvider;
        $rows = $provider->parse($this->upload('questions.csv', "\xEF\xBB\xBFprompt,answer_type,exact_answer,audience_tags,country\n\"Name the colour, in French\",text,rouge, Adults | Families ,\n"));

        $this->assertSame(' Adults | Families ', $rows[0]['audience_tags']);
        $this->assertSame('Name the colour, in French', $rows[0]['prompt']);
        $candidate = $provider->normalize($rows[0]);
        $this->assertSame(['Adults', 'Families'], $candidate['audience_tags']);
        $this->assertNull($candidate['country']);
    }

    public function test_json_accepts_both_documented_containers_and_preserves_answer_arrays(): void
    {
        $provider = new JsonProvider;
        $question = ['prompt' => 'Name a primary additive colour.', 'answer_type' => 'text', 'exact_answer' => 'red', 'alternative_answers' => ['green', 'blue']];
        foreach ([[$question], ['questions' => [$question]]] as $document) {
            $rows = $provider->parse($this->upload('questions.json', json_encode($document)));
            $this->assertSame([$question], $rows);
            $this->assertSame(['green', 'blue'], $provider->normalize($rows[0])['alternative_answers']);
        }
    }

    public function test_source_identity_is_independent_of_answer_order_and_metadata_but_not_correctness(): void
    {
        $provider = new JsonProvider;
        $first = ['prompt' => 'Choose A.', 'answer_type' => 'multiple_choice', 'options' => ['A', 'B', 'C'], 'correct_option' => 0];
        $reordered = [...$first, 'options' => ['C', 'A', 'B'], 'correct_option' => 1, 'category' => 'Letters'];
        $differentAnswer = [...$reordered, 'correct_option' => 2];

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $provider->sourceFingerprint($first));
        $this->assertSame($provider->sourceFingerprint($first), $provider->sourceFingerprint($reordered));
        $this->assertNotSame($provider->sourceFingerprint($first), $provider->sourceFingerprint($differentAnswer));
        $this->assertSame(64, strlen($provider->sourceFingerprint(['prompt' => ['bad'], 'unsupported' => true])));
    }

    public function test_unknown_json_fields_remain_in_original_row_but_fail_normalization(): void
    {
        $provider = new JsonProvider;
        $raw = ['prompt' => 'Example?', 'answer_type' => 'text', 'exact_answer' => 'Example', 'image_url' => 'https://example.invalid/image.png'];
        $this->assertSame([$raw], $provider->parse($this->upload('questions.json', json_encode([$raw]))));
        $this->expectException(ValidationException::class);
        $provider->normalize($raw);
    }

    #[DataProvider('invalidTextFiles')]
    public function test_rejects_invalid_text_file_structure(string $extension, string $contents): void
    {
        $provider = $extension === 'csv' ? new CsvProvider : new JsonProvider;
        $this->expectException(ValidationException::class);
        $provider->parse($this->upload('questions.'.$extension, $contents));
    }

    public static function invalidTextFiles(): array
    {
        return [
            'invalid encoding' => ['csv', "prompt,answer_type\n\xE9,text\n"],
            'null bytes' => ['csv', "prompt,answer_type\nquestion\0,text\n"],
            'duplicate columns' => ['csv', "prompt,answer_type,prompt\na,text,a\n"],
            'unsupported column' => ['csv', "prompt,answer_type,media_url\na,text,x\n"],
            'inconsistent columns' => ['csv', "prompt,answer_type\na,text,extra\n"],
            'no question rows' => ['csv', "prompt,answer_type\n"],
            'malformed json' => ['json', '{"questions": [}'],
            'object not list' => ['json', '{"prompt":"q","answer_type":"text"}'],
            'scalar row' => ['json', '[123]'],
            'list row' => ['json', '[["q","text"]]'],
            'empty list' => ['json', '[]'],
        ];
    }

    public function test_file_and_row_limits_apply_even_when_a_caller_supplies_an_excessive_limit(): void
    {
        $provider = new CsvProvider;
        try {
            $provider->parse($this->upload('questions.csv', "prompt,answer_type\n".str_repeat("Question,text\n", 1001)), 5000);
            $this->fail('The absolute row limit must be enforced.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->expectException(ValidationException::class);
        $provider->parse($this->upload('questions.csv', str_repeat('a', 2 * 1024 * 1024 + 1)), 500, 99999);
    }

    public function test_configured_lower_limits_are_enforced(): void
    {
        $provider = new JsonProvider;
        $raw = ['prompt' => 'Q?', 'answer_type' => 'text', 'exact_answer' => 'A'];
        $this->expectException(ValidationException::class);
        $provider->parse($this->upload('questions.json', json_encode([$raw, $raw])), 1);
    }

    public function test_xlsx_reads_shared_strings_without_interpreting_cell_formats(): void
    {
        $provider = new XlsxProvider;
        $template = $provider->template();
        $file = $this->upload('questions.xlsx', $template['contents']);
        $zip = new ZipArchive;
        $zip->open($file->getRealPath());
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet = str_replace('<c r="A2" t="inlineStr"><is><t>Which shape has three sides?</t></is></c>', '<c r="A2" t="s"><v>0</v></c>', $sheet);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><r><t>A café </t></r><r><t>question?</t></r></si></sst>');
        $zip->close();

        $this->assertSame('A café question?', $provider->parse($file)[0]['prompt']);
    }

    #[DataProvider('unsafeWorkbooks')]
    public function test_xlsx_rejects_unsafe_or_unsupported_content(string $entry, string $contents): void
    {
        $provider = new XlsxProvider;
        $file = $this->upload('questions.xlsx', $provider->template()['contents']);
        $zip = new ZipArchive;
        $zip->open($file->getRealPath());
        $zip->addFromString($entry, $contents);
        $zip->close();

        $this->expectException(ValidationException::class);
        $provider->parse($file);
    }

    public static function unsafeWorkbooks(): array
    {
        return [
            'cached formula' => ['xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><f>1+1</f><v>2</v></c></row></sheetData></worksheet>'],
            'external relationship' => ['xl/_rels/sheet1.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Target="https://example.invalid/" TargetMode="External"/></Relationships>'],
            'document entity' => ['xl/sharedStrings.xml', '<!DOCTYPE sst [<!ENTITY example SYSTEM "file:///etc/passwd">]><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>&example;</t></si></sst>'],
            'expanded entry limit' => ['xl/oversize.xml', str_repeat('x', 4 * 1024 * 1024 + 1)],
            'unsafe archive path' => ['../outside.xml', 'outside'],
            'macro content' => ['xl/vbaProject.bin', 'macro'],
            'embedded object' => ['xl/embeddings/object.bin', 'object'],
        ];
    }

    public function test_legacy_excel_extension_is_rejected_explicitly(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Legacy .xls');
        (new XlsxProvider)->parse($this->upload('questions.xls', 'old workbook'));
    }

    public function test_source_normalization_does_not_accept_two_conflicting_answer_schemas(): void
    {
        $this->expectException(ValidationException::class);
        FileQuestionSchema::normalize(['prompt' => 'Q?', 'answer_type' => 'multiple_choice', 'options' => ['A', 'B'], 'option_a' => 'C', 'correct_option' => 0]);
    }

    public function test_blank_optional_gameplay_columns_use_existing_question_defaults(): void
    {
        $candidate = FileQuestionSchema::normalize([
            'prompt' => 'Name the letter A.', 'answer_type' => 'text', 'exact_answer' => 'A',
            'answer_mode' => '', 'buzzer_delivery' => '', 'is_tiebreaker' => '',
        ]);

        $this->assertNull($candidate['answer_mode']);
        $this->assertArrayNotHasKey('buzzer_delivery', $candidate);
        $this->assertArrayNotHasKey('is_tiebreaker', $candidate);
        $this->assertSame('A', QuestionContent::validate($candidate)['exact_answer']);
    }

    public function test_registry_rejects_provider_identifiers_and_versions_that_cannot_be_stored_or_routed(): void
    {
        $provider = new class extends AbstractFileProvider
        {
            public string $providerId = 'example';

            public string $providerVersion = '1';

            public function id(): string
            {
                return $this->providerId;
            }

            public function name(): string
            {
                return 'Example';
            }

            public function version(): string
            {
                return $this->providerVersion;
            }

            public function parse(UploadedFile $file, int $maxRows = 500, int $maxFileKiB = 2048): array
            {
                return [];
            }

            public function extensions(): array
            {
                return ['example'];
            }

            public function template(): array
            {
                return [];
            }
        };
        app()->instance($provider::class, $provider);
        config(['catalogue_providers.providers' => [$provider::class]]);
        foreach ([['Invalid ID', '1'], ['example', ''], ['example', str_repeat('v', 51)]] as [$id, $version]) {
            $provider->providerId = $id;
            $provider->providerVersion = $version;
            try {
                app(CatalogueProviderRegistry::class)->all();
                $this->fail('A malformed provider registration must fail before it reaches routes or storage.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('route-safe identifier', $exception->getMessage());
            }
        }
    }

    private function upload(string $name, string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'catalogue-test-');
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }
}
