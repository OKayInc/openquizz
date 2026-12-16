<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\GenerationBrief;
use App\Http\Middleware\RequireCatalogueApiScope;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CatalogueOpenApiContractTest extends TestCase
{
    private function contract(): array
    {
        return json_decode(file_get_contents(base_path('docs/openapi/catalogue-v1.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_every_v1_operation_and_required_scope_matches_the_documented_contract(): void
    {
        $contract = $this->contract();
        $actual = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $path = '/'.substr($route->uri(), strlen('api/v1/'));
            $scopes = [];
            foreach ($route->gatherMiddleware() as $middleware) {
                if (str_starts_with($middleware, RequireCatalogueApiScope::class.':')) {
                    $scopes = [...$scopes, ...explode(',', substr($middleware, strlen(RequireCatalogueApiScope::class) + 1))];
                }
            }
            sort($scopes);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $actual[$method.' '.$path] = $scopes;
            }
        }
        $documented = [];
        $operationIds = [];
        foreach ($contract['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $scopes = $operation['x-required-scopes'];
                sort($scopes);
                $documented[strtoupper($method).' '.$path] = $scopes;
                $this->assertNotContains($operation['operationId'], $operationIds);
                $operationIds[] = $operation['operationId'];
            }
        }
        ksort($actual);
        ksort($documented);
        $this->assertSame($actual, $documented);
        $implementedScopes = array_keys(CatalogueApiTokens::SCOPES);
        $documentedScopes = array_keys($contract['x-scopes']);
        sort($implementedScopes);
        sort($documentedScopes);
        $this->assertSame($implementedScopes, $documentedScopes);
        $this->assertCount(9, $documentedScopes);
    }

    public function test_local_schema_references_resolve_and_private_generation_fields_are_separate(): void
    {
        $contract = $this->contract();
        $visit = function (array $node) use (&$visit, $contract): void {
            if (isset($node['$ref'])) {
                $reference = $node['$ref'];
                $this->assertStringStartsWith('#/', $reference);
                $target = $contract;
                foreach (explode('/', substr($reference, 2)) as $part) {
                    $part = str_replace(['~1', '~0'], ['/', '~'], $part);
                    $this->assertArrayHasKey($part, $target, 'Unresolved OpenAPI reference: '.$reference);
                    $target = $target[$part];
                }
            }
            foreach ($node as $value) {
                if (is_array($value)) {
                    $visit($value);
                }
            }
        };
        $visit($contract);
        $schemas = $contract['components']['schemas'];
        $this->assertSame(GenerationBrief::FIELDS, array_keys($schemas['GenerationBrief']['properties']));
        foreach (['input', 'provider_snapshot', 'saved_response', 'api_key', 'reference_text'] as $privateField) {
            $this->assertArrayNotHasKey($privateField, $schemas['GenerationReceipt']['properties']);
        }
        $this->assertArrayHasKey('input', $schemas['GenerationDetail']['properties']);
        $this->assertArrayNotHasKey('brief', $schemas['GenerationScheduleReceipt']['properties']);
        $this->assertArrayHasKey('brief', $schemas['GenerationScheduleDetail']['properties']);
        $this->assertSame(['name', 'interval_hours', 'active'], array_keys($schemas['GenerationScheduleUpdate']['properties']));
        $this->assertFalse($schemas['GenerationScheduleUpdate']['additionalProperties']);
        $this->assertFalse($schemas['ExternalAiSubmission']['additionalProperties']);
    }

    public function test_documented_generation_examples_use_valid_briefs_and_safe_receipts(): void
    {
        $contract = $this->contract();
        $operation = $contract['paths']['/generations']['post'];
        $input = $operation['requestBody']['content']['application/json']['example'];
        $provider = $input['provider_id'];
        unset($input['provider_id']);
        $brief = GenerationBrief::validate($input);
        $this->assertSame('openai', $provider);
        $this->assertSame('CA', $brief['country']);
        $this->assertSame('Grade 6', $brief['education_level']);
        $receipt = $operation['responses']['202']['content']['application/json']['example']['data'];
        $this->assertSame('queued', $receipt['status']);
        $this->assertSame($brief['amount'], $receipt['amount']);
        $this->assertArrayNotHasKey('input', $receipt);
        $this->assertArrayNotHasKey('api_key', $receipt);
        $schedule = $contract['paths']['/generation-schedules']['post']['requestBody']['content']['application/json']['example'];
        $this->assertFalse($schedule['active']);
        $this->assertSame(168, $schedule['interval_hours']);
        $this->assertSame($brief, GenerationBrief::validate($schedule['brief']));
    }
}
