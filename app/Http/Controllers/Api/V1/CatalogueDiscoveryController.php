<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueMetadata;
use App\Domain\Questions\CatalogueProviderSettings;
use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\CatalogueReviewSettings;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionClassificationOptions;
use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogueApiResources;
use App\Http\Support\CatalogueApiRequest;
use App\Http\Support\CatalogueGenerationRequest;
use App\Models\CatalogueVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class CatalogueDiscoveryController extends Controller
{
    public function capabilities(Request $request): JsonResponse
    {
        CatalogueApiRequest::input($request, []);

        return response()->json(['data' => [
            'api_version' => 'v1',
            'scopes' => $request->attributes->get('catalogue_api_token')->scopes,
            'question_fields' => [...CatalogueQuestionController::CONTENT_FIELDS, ...CatalogueMetadata::FIELDS],
            'limits' => [
                'max_page_size' => 100, 'max_import_rows' => 1000,
                'max_import_file_kib' => 2048, 'max_question_images' => 8,
                'max_image_kib' => 2048, 'max_answer_options' => 8,
                'max_generation_questions' => 10, 'max_generation_output_tokens' => 16000,
                'max_generation_reference_characters' => 12000, 'max_generation_interval_hours' => 168,
            ],
            'classification' => [
                'education_levels' => array_values(QuestionClassificationOptions::educationLevels()),
                'countries' => QuestionClassificationOptions::countries(),
                'audience_suggestions' => QuestionClassificationOptions::audienceSuggestions(),
            ],
            'idempotency_header' => 'Idempotency-Key',
            'catalogue_writes' => 'private_immutable_revisions',
            'publication' => 'human_review',
            'ai_review' => 'explicit_start_and_human_acceptance',
            'ai_review_checks' => CatalogueReviews::CHECKS,
            'review' => [
                'request_scope' => 'reviews:request', 'write_scope' => 'reviews:write',
                'result_source_scopes' => ['catalogue_version' => 'catalogue:read', 'import_item' => 'imports:read'],
                'human_acceptance' => 'web_only', 'graphics' => 'explicit_optional_generation',
                'max_reference_characters' => 12000,
                'providers' => array_values(app(CatalogueReviewSettings::class)->descriptors($request->user())),
            ],
            'generation' => [
                'input_fields' => ['provider_id', ...CatalogueGenerationRequest::BRIEF_FIELDS, 'submission_key'],
                'read_scope' => 'generation:read', 'write_scope' => 'generation:write',
                'result' => 'private_pending_ai_imports', 'graphics' => 'suggestions_only',
                'references' => 'supplied_text_only', 'schedule_intervals' => 'elapsed_hours',
                'provider_calls_window_hours' => 24,
                'external' => ['provider_id' => 'external_ai', 'scope' => 'imports:write',
                    'endpoint' => route('api.v1.generations.external')],
            ],
        ]]);
    }

    public function questionTypes(Request $request): JsonResponse
    {
        CatalogueApiRequest::input($request, []);

        return response()->json(['data' => [
            ['id' => 'multiple_choice', 'label' => 'Multiple choice'],
            ['id' => 'text', 'label' => 'Text'],
            ['id' => 'number', 'label' => 'Number'],
            ['id' => 'date', 'label' => 'Date'],
        ]]);
    }

    public function providers(Request $request, CatalogueProviderSettings $settings, CatalogueAiSettings $aiSettings): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $providers = $settings->descriptors($request->user());
        $generationSettings = $aiSettings->descriptors($request->user());

        return response()->json(['data' => array_values(array_map(fn (array $provider): array => [
            'id' => $provider['id'], 'name' => $provider['name'], 'version' => $provider['version'],
            'capabilities' => $provider['capabilities'], 'enabled' => $provider['enabled'],
            'requires_enrichment' => $provider['requires_enrichment'],
            'extensions' => $provider['extensions'], 'max_batch_size' => $provider['max_batch_size'],
            'max_file_kib' => $provider['config']['max_file_kib'] ?? null,
            'generation' => $provider['generation'],
            'generation_settings' => isset($generationSettings[$provider['id']])
                ? array_intersect_key($generationSettings[$provider['id']], array_flip([
                    'configured', 'model', 'max_output_tokens', 'daily_request_limit',
                    'author_daily_request_limit', 'max_active_requests',
                ])) : null,
        ], $providers))]);
    }

    public function categories(Request $request): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, ['q', 'page', 'per_page']), [
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $query = $this->visible($request->user())->whereNotNull('category');
        if (isset($filters['q'])) {
            $query->whereLike('category', '%'.$filters['q'].'%');
        }
        $page = $query->select('category')->groupBy('category')->orderBy('category')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, function (CatalogueVersion $entry) use ($request): array {
            // Bound nested choices too: a large category must not make discovery unbounded.
            $subcategories = $this->visible($request->user())->where('category', $entry->category)
                ->whereNotNull('subcategory')->select('subcategory')->distinct()->orderBy('subcategory')
                ->limit(101)->pluck('subcategory');

            return [
                'name' => $entry->category, 'subcategories' => $subcategories->take(100)->values()->all(),
                'subcategories_truncated' => $subcategories->count() > 100,
            ];
        });
    }

    private function visible(User $actor): Builder
    {
        return CatalogueVersion::query()->where(fn ($query) => $query->where('status', 'published')
            ->orWhereIn('id', QuestionCatalogue::latestOwned($actor)->where('status', '!=', 'retired')->select('id')));
    }
}
