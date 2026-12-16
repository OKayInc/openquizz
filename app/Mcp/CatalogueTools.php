<?php

namespace App\Mcp;

use App\Domain\Questions\CatalogueReviews;
use App\Http\Controllers\Api\V1\CatalogueActionsController;
use App\Http\Controllers\Api\V1\CatalogueDiscoveryController;
use App\Http\Controllers\Api\V1\CatalogueGenerationController;
use App\Http\Controllers\Api\V1\CatalogueImportController;
use App\Http\Controllers\Api\V1\CatalogueQuestionController;

/** Fixed, reviewed tool-to-controller map. No supplied URL, class or actor is ever dispatched. */
final class CatalogueTools
{
    public static function definitions(): array
    {
        $string = fn (int $max = 120): array => ['type' => 'string', 'maxLength' => $max];
        $enum = fn (array $values): array => ['type' => 'string', 'enum' => $values];
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        $page = ['page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000], 'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]];
        $difficulty = $enum(['easy', 'medium', 'hard']);
        $types = ['multiple_choice', 'text', 'number', 'date'];
        $question = [
            'type' => 'object',
            'properties' => [
                'prompt' => $string(10000), 'answer_type' => $enum($types), 'exact_answer' => $string(2000),
                'options' => ['type' => 'array', 'items' => $string(1000), 'minItems' => 2, 'maxItems' => 8],
                'alternative_answers' => ['type' => 'array', 'items' => $string(2000), 'maxItems' => 100],
                'correct_option' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 7, 'description' => 'Zero-based index of the correct choice.'],
                'category' => $string(), 'subcategory' => $string(), 'tags' => $string(255), 'difficulty' => $difficulty,
                'language' => $string(35), 'country' => $string(2), 'education_level' => $string(80),
                'audience_tags' => ['type' => 'array', 'items' => $string(60), 'maxItems' => 20],
                'geographic_relevance' => $string(255), 'source' => $string(500), 'supporting_references' => $string(10000),
                'licence' => $string(255), 'copyright' => $string(500),
                'time_limit_seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3600],
                'recommended_correct_points' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000000],
                'recommended_incorrect_penalty' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000000],
            ],
            'required' => ['prompt', 'answer_type'], 'additionalProperties' => false,
        ];
        $definition = static function (string $name, string $description, string $controller, string $action, string $scope, array $properties = [], array $required = [], array $path = [], bool $write = false, bool $idempotent = true, bool $openWorld = false): array {
            return compact('name', 'description', 'controller', 'action', 'scope', 'properties', 'required', 'path', 'write', 'idempotent', 'openWorld');
        };

        return [
            $definition('catalogue_capabilities', 'Read catalogue fields, classification choices, limits and your granted scopes.', CatalogueDiscoveryController::class, 'capabilities', 'catalogue:read'),
            $definition('catalogue_question_types', 'Read supported answer types.', CatalogueDiscoveryController::class, 'questionTypes', 'catalogue:read'),
            $definition('catalogue_categories', 'Find categories and subcategories visible to your account.', CatalogueDiscoveryController::class, 'categories', 'catalogue:read', ['q' => $string(), ...$page]),
            $definition('catalogue_questions', 'List your questions or published global questions. Paid answer content and other authors\' private questions remain protected.', CatalogueQuestionController::class, 'index', 'catalogue:read', [
                'scope' => $enum(['mine', 'global']), 'q' => $string(), 'access' => $enum(['free', 'paid']), 'difficulty' => $difficulty,
                'category' => $string(), 'subcategory' => $string(), 'language' => $string(35),
                'status' => $enum(['active', 'all', 'private', 'pending', 'published', 'rejected', 'retired']), 'answer_type' => $enum($types), ...$page,
            ]),
            $definition('catalogue_question', 'Read one accessible immutable question revision.', CatalogueQuestionController::class, 'show', 'catalogue:read', ['version' => $uuid], ['version'], ['version']),
            $definition('catalogue_question_statistics', 'Read question statistics your account may see.', CatalogueQuestionController::class, 'statistics', 'statistics:read', ['version' => $uuid], ['version'], ['version']),
            $definition('catalogue_imports', 'List your staged import batches.', CatalogueImportController::class, 'index', 'imports:read', ['provider_id' => $string(50), 'status' => $enum(['queued', 'running', 'waiting', 'complete', 'paused', 'failed']), ...$page]),
            $definition('catalogue_import', 'Read one of your import batch receipts.', CatalogueImportController::class, 'show', 'imports:read', ['batch' => $uuid], ['batch'], ['batch']),
            $definition('catalogue_import_items', 'List staged item status and validation results in your batch.', CatalogueImportController::class, 'items', 'imports:read', [
                'batch' => $uuid, 'status' => $enum(['pending_review', 'pending_ai', 'invalid', 'duplicate', 'imported', 'rejected']), ...$page,
            ], ['batch'], ['batch']),
            $definition('catalogue_import_item', 'Read the content and validation results of one of your staged questions.', CatalogueImportController::class, 'item', 'imports:read', ['batch' => $uuid, 'item' => $uuid], ['batch', 'item'], ['batch', 'item']),
            $definition('submit_generated_questions', 'Stage questions produced by ChatGPT or another external AI. Records external AI provenance and mandatory AI review. It does not publish, promote or claim accuracy. Keep the same submission_key when retrying the same batch.', CatalogueGenerationController::class, 'submitExternal', 'imports:write', [
                'questions' => ['type' => 'array', 'items' => $question, 'minItems' => 1, 'maxItems' => 1000], 'submission_key' => $uuid,
            ], ['questions', 'submission_key'], write: true),
            $definition('request_question_review', 'Record an AI review request for one of your staged items or question revisions. A receipt does not mean the review is complete.', CatalogueActionsController::class, 'requestReview', 'reviews:request', [
                'target_type' => $enum(['catalogue_version', 'import_item']), 'target_id' => $uuid,
                'checks' => ['type' => 'array', 'items' => $enum(CatalogueReviews::CHECKS), 'minItems' => 1, 'uniqueItems' => true],
                'provider_id' => $string(50), 'reference_text' => $string(12000),
                'submission_key' => $uuid,
            ], ['target_type', 'target_id', 'submission_key'], write: true),
            $definition('question_review', 'Read one of your AI review request receipts.', CatalogueActionsController::class, 'review', 'reviews:request', ['review' => $uuid], ['review'], ['review']),
            $definition('question_review_result', 'Read your AI review findings and proposed question. Also requires imports:read for a staged question or catalogue:read for a catalogue version. AI results are proposals awaiting human acceptance.', CatalogueActionsController::class, 'reviewResult', 'reviews:request', ['review' => $uuid], ['review'], ['review']),
            $definition('start_question_review', 'Start or resume an AI review using your configured paid review allowance. Recording a request alone does not start processing. Results require human acceptance.', CatalogueActionsController::class, 'startReview', 'reviews:write', ['review' => $uuid], ['review'], ['review'], write: true, openWorld: true),
            $definition('cancel_question_review', 'Cancel an AI review that has not started a provider call. An in-progress provider call cannot be cancelled.', CatalogueActionsController::class, 'cancelReview', 'reviews:write', ['review' => $uuid], ['review'], ['review'], write: true),
            $definition('generate_review_graphic', 'Generate one private illustration for your reviewed question using the configured paid image allowance. A human must choose whether to attach it. Reuse submission_key only to retry the same illustration request.', CatalogueActionsController::class, 'reviewGraphic', 'reviews:write', ['review' => $uuid, 'prompt' => $string(4000), 'submission_key' => $uuid], ['review', 'prompt', 'submission_key'], ['review'], write: true, openWorld: true),
            $definition('question_generations', 'List your native AI generation requests and status.', CatalogueGenerationController::class, 'index', 'generation:read', ['provider_id' => $string(50), ...$page]),
            $definition('question_generation', 'Read one native AI generation request and its resulting batch identifier. Import read permission is needed to inspect generated answers.', CatalogueGenerationController::class, 'show', 'generation:read', ['generation' => $uuid], ['generation'], ['generation']),
            $definition('generate_questions', 'Request native AI generation using your configured provider and paid allowance. Generated questions enter private staging and require AI and human review. Reuse the UUID submission_key only when retrying the same brief.', CatalogueGenerationController::class, 'store', 'generation:write', [
                'provider_id' => $string(50), 'topic' => $string(1000), 'amount' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'answer_types' => ['type' => 'array', 'items' => $enum($types), 'minItems' => 1, 'maxItems' => 4, 'uniqueItems' => true],
                'category' => $string(), 'subcategory' => $string(), 'language' => $string(35), 'difficulty' => $difficulty,
                'education_level' => $string(80), 'country' => $string(2), 'audience_tags' => ['type' => 'array', 'items' => $string(60), 'maxItems' => 20],
                'geographic_relevance' => $string(255), 'reference_text' => $string(12000), 'graphics' => $enum(['none', 'suggest']),
                'max_output_tokens' => ['type' => 'integer', 'minimum' => 512, 'maximum' => 16000], 'submission_key' => $uuid,
            ], ['provider_id', 'topic', 'amount', 'submission_key'], write: true, openWorld: true),
            $definition('resume_question_generation', 'Resume your paused native generation request. It may use the configured paid AI allowance.', CatalogueGenerationController::class, 'resume', 'generation:write', ['generation' => $uuid], ['generation'], ['generation'], write: true, idempotent: false, openWorld: true),
            $definition('cancel_question_generation', 'Cancel your queued, waiting or paused native generation request. Running provider calls cannot be cancelled by this tool.', CatalogueGenerationController::class, 'cancel', 'generation:write', ['generation' => $uuid], ['generation'], ['generation'], write: true),
        ];
    }
}
