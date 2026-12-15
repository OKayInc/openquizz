<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Questions\AnswerType;
use App\Domain\Questions\CatalogueMetadata;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Domain\Scoring\CatalogueStatistics;
use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogueApiResources;
use App\Http\Support\CatalogueApiRequest;
use App\Models\CatalogueVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CatalogueQuestionController extends Controller
{
    public const CONTENT_FIELDS = [
        'prompt', 'answer_type', 'exact_answer', 'options', 'correct_option',
        'option_images', 'remove_option_images', 'question_images',
        'answer_mode', 'buzzer_delivery', 'alternative_answers', 'is_tiebreaker',
        'time_limit_seconds', 'prompt_image_ids', 'option_media_ids',
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, [
            'scope', 'q', 'access', 'difficulty', 'category', 'subcategory', 'language',
            'status', 'answer_type', 'page', 'per_page',
        ]), [
            'scope' => ['sometimes', 'required', 'in:mine,global'],
            'q' => ['nullable', 'string', 'max:120'],
            'access' => ['nullable', 'in:free,paid'],
            'difficulty' => ['nullable', 'in:easy,medium,hard'],
            'category' => ['nullable', 'string', 'max:120'],
            'subcategory' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', 'string', 'max:35'],
            'status' => ['nullable', 'in:active,all,private,pending,published,rejected,retired'],
            'answer_type' => ['nullable', Rule::enum(AnswerType::class)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $scope = $filters['scope'] ?? 'mine';
        $query = $scope === 'mine' ? QuestionCatalogue::latestOwned($request->user())
            : CatalogueVersion::query()->where('status', 'published');
        if ($scope === 'mine') {
            $status = $filters['status'] ?? 'active';
            if ($status === 'active') {
                $query->where('status', '!=', 'retired');
            } elseif ($status !== 'all') {
                $query->where('status', $status);
            }
        } elseif (isset($filters['status']) && ! in_array($filters['status'], ['all', 'published'], true)) {
            throw ValidationException::withMessages(['status' => 'The global catalogue contains published versions only.']);
        }
        if (isset($filters['q'])) {
            $query->where(fn ($where) => $where->whereLike('prompt', '%'.$filters['q'].'%')
                ->orWhereLike('tags', '%'.$filters['q'].'%')->orWhereLike('category', '%'.$filters['q'].'%')
                ->orWhereLike('subcategory', '%'.$filters['q'].'%'));
        }
        foreach (['access', 'difficulty', 'category', 'subcategory', 'language', 'answer_type'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $page = $query->with('item')->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), [
                'id', 'catalogue_item_id', 'revision', 'prompt', 'answer_type', 'category',
                'subcategory', 'tags', 'difficulty', 'language', 'access', 'status', 'created_at', 'updated_at',
            ], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, fn (CatalogueVersion $version): array => CatalogueApiResources::versionSummary($version, $request->user()));
    }

    public function show(Request $request, string $version): JsonResponse
    {
        CatalogueApiRequest::input($request, []);

        return response()->json(['data' => CatalogueApiResources::versionDetail($this->viewable($request, $version), $request->user())]);
    }

    public function store(Request $request, ManageCatalogue $catalogue): JsonResponse
    {
        $data = CatalogueApiRequest::input($request, [...self::CONTENT_FIELDS, ...CatalogueMetadata::FIELDS, 'submission_key']);
        $data['submission_key'] = CatalogueApiRequest::submission($request);
        // Integrations must not turn unknown source geography into a Canadian fact.
        $data['country'] ??= null;
        $version = $catalogue->save($request->user(), null, $data);

        return $this->saved($version);
    }

    public function revise(Request $request, string $version, ManageCatalogue $catalogue): JsonResponse
    {
        $data = CatalogueApiRequest::input($request, [...self::CONTENT_FIELDS, ...CatalogueMetadata::FIELDS, 'submission_key', 'fingerprint']);
        $data['submission_key'] = CatalogueApiRequest::submission($request);
        $previous = CatalogueVersion::query()->whereHas('item', fn ($items) => $items->where('owner_id', $request->user()->id))
            ->findOrFail($version);
        // ManageCatalogue validates the fingerprint and replays before its latest-revision check.
        $version = $catalogue->save($request->user(), $previous, $data);

        return $this->saved($version);
    }

    public function media(Request $request, string $version, string $media): StreamedResponse
    {
        CatalogueApiRequest::input($request, []);
        $version = $this->viewable($request, $version);
        abort_if(QuestionCatalogue::locked($request->user(), $version), 403);
        $image = $version->media()->findOrFail($media);

        return QuestionMedia::response($image->path, $image->mime);
    }

    public function statistics(Request $request, string $version, CatalogueStatistics $statistics): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $version = $this->viewable($request, $version);
        abort_if(QuestionCatalogue::locked($request->user(), $version), 403);

        return response()->json(['data' => [
            'catalogue_version_id' => $version->id,
            'statistics' => $statistics->forVersion($version),
        ]]);
    }

    public function submitForReview(Request $request, string $version, ManageCatalogue $catalogue): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $submission = CatalogueApiRequest::submission($request);
        // The shared bulk command locks this one owned, current version and makes
        // a repeated request while it is pending harmless before invoking moderation.
        $catalogue->bulk($request->user(), [$version], 'submit', $submission);
        $version = CatalogueVersion::query()->findOrFail($version);

        return response()->json(['data' => CatalogueApiResources::versionReceipt($version)]);
    }

    private function viewable(Request $request, string $id): CatalogueVersion
    {
        $version = CatalogueVersion::query()->with(['item', 'media'])->findOrFail($id);
        QuestionCatalogue::authorizeView($request->user(), $version);
        // Moderator access to other authors' pending content stays in the human review UI.
        abort_unless($version->item->owner_id === $request->user()->id || $version->status === 'published', 404);

        return $version;
    }

    private function saved(CatalogueVersion $version): JsonResponse
    {
        return response()->json(['data' => CatalogueApiResources::versionReceipt($version)], $version->wasRecentlyCreated ? 201 : 200)
            ->header('Location', route('api.v1.catalogue.questions.show', $version->id));
    }
}
