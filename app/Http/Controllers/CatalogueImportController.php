<?php

namespace App\Http\Controllers;

use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueProviderSettings;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\FileCatalogueProvider;
use App\Domain\Questions\Providers\OpenTdbProvider;
use App\Domain\Questions\Providers\RemoteCatalogueProvider;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionClassificationOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CatalogueImportController extends Controller
{
    private const BATCH_STATUSES = [
        'queued' => 'Queued',
        'running' => 'Fetching questions',
        'waiting' => 'Waiting to retry',
        'complete' => 'Ready to review',
        'paused' => 'Paused',
        'failed' => 'Stopped with an error',
    ];

    private const ITEM_STATUSES = [
        'pending_review' => 'Needs your review',
        'pending_ai' => 'Awaiting AI review',
        'invalid' => 'Needs correction',
        'duplicate' => 'Duplicate',
        'imported' => 'Added to catalogue',
        'rejected' => 'Rejected',
    ];

    public function index(Request $request, CatalogueImports $imports, CatalogueProviderSettings $settings): Response
    {
        $providers = $settings->descriptors($request->user());
        $filters = $request->validate([
            'provider_id' => ['nullable', Rule::in(array_keys($providers))],
            'status' => ['nullable', Rule::in(array_keys(self::BATCH_STATUSES))],
        ]);
        $batches = $imports->query($request->user());
        foreach (['provider_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $batches->where($field, $filters[$field]);
            }
        }

        return response()->view('catalogue.imports.index', [
            'batches' => $batches->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString(),
            'providers' => $providers,
            'filters' => $filters,
            'batchStatuses' => self::BATCH_STATUSES,
            'playing' => QuestionCatalogue::playing($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, CatalogueImports $imports, CatalogueProviderSettings $settings): Response
    {
        $imports->authorize($request->user());
        $providers = $settings->descriptors($request->user());
        $fileProviders = array_filter($providers, fn (array $provider): bool => $provider['extensions'] !== []);

        return response()->view('catalogue.imports.create', [
            'providers' => $providers,
            'fileProviders' => $fileProviders,
            'fileExtensions' => implode(',', array_map(fn (string $extension): string => '.'.$extension, array_unique(Arr::flatten(array_column($fileProviders, 'extensions'))))),
            'categories' => OpenTdbProvider::categories(),
            'playing' => QuestionCatalogue::playing($request->user()),
            'fileSubmissionKey' => (string) Str::uuid7(),
            'remoteSubmissionKey' => (string) Str::uuid7(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function storeFile(Request $request, CatalogueImports $imports, CatalogueProviderRegistry $registry): RedirectResponse
    {
        $imports->authorize($request->user());
        $data = $request->validate([
            'provider_id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,49}$/'],
            'file' => ['required', 'file', 'max:2048'],
            'submission_key' => ['required', 'uuid'],
        ]);
        if (! $registry->get($data['provider_id']) instanceof FileCatalogueProvider) {
            throw ValidationException::withMessages(['provider_id' => 'Choose a registered file import provider.']);
        }
        $batch = $imports->startFile($request->user(), $data['provider_id'], $request->file('file'), Arr::except($data, 'file'));

        return redirect()->route('catalogue.imports.show', $batch)
            ->with('status', 'File staged privately. Review the questions before adding them to your catalogue.');
    }

    public function storeOpenTdb(Request $request, CatalogueImports $imports): RedirectResponse
    {
        $imports->authorize($request->user());
        $data = $request->validate([
            'submission_key' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000'],
            'category' => ['nullable', 'integer', Rule::in(array_keys(OpenTdbProvider::categories()))],
            'difficulty' => ['nullable', 'in:easy,medium,hard'],
            'type' => ['nullable', 'in:multiple,boolean'],
        ]);
        $batch = $imports->startRemote($request->user(), 'opentdb', $data);

        return redirect()->route('catalogue.imports.show', $batch)
            ->with('status', 'Open Trivia Database import queued. Its questions will wait for AI review before they can enter the catalogue.');
    }

    public function show(Request $request, string $batch, CatalogueImports $imports, CatalogueProviderSettings $settings, CatalogueProviderRegistry $registry): Response
    {
        $batch = $imports->find($request->user(), $batch);
        $filters = $request->validate(['status' => ['nullable', Rule::in(array_keys(self::ITEM_STATUSES))]]);
        $items = $batch->items()->orderBy('position')->orderBy('id');
        if (isset($filters['status'])) {
            $items->where('status', $filters['status']);
        }
        $providers = $settings->descriptors($request->user());

        return response()->view('catalogue.imports.show', [
            'batch' => $batch,
            'items' => $items->paginate(25)->withQueryString(),
            'provider' => $providers[$batch->provider_id] ?? null,
            'filters' => $filters,
            'batchStatuses' => self::BATCH_STATUSES,
            'itemStatuses' => self::ITEM_STATUSES,
            'playing' => QuestionCatalogue::playing($request->user()),
            'remoteProvider' => ($registry->all()[$batch->provider_id] ?? null) instanceof RemoteCatalogueProvider,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function item(Request $request, string $batch, string $item, CatalogueImports $imports, CatalogueProviderSettings $settings): Response
    {
        $batch = $imports->find($request->user(), $batch);
        $item = $batch->items()->findOrFail($item);
        $providers = $settings->descriptors($request->user());

        return response()->view('catalogue.imports.item', [
            'batch' => $batch,
            'item' => $item,
            'provider' => $providers[$batch->provider_id] ?? null,
            'itemStatuses' => self::ITEM_STATUSES,
            'playing' => QuestionCatalogue::playing($request->user()),
            'preview' => $this->preview($item->candidate ?? []),
            'rawJson' => $this->json($item->raw_payload ?? []),
            'candidateJson' => $this->json($item->candidate ?? []),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function resume(Request $request, string $batch, CatalogueImports $imports): RedirectResponse
    {
        $batch = $imports->find($request->user(), $batch);
        $imports->resume($request->user(), $batch);

        return redirect()->route('catalogue.imports.show', $batch)
            ->with('status', 'The import has been queued to continue. Already staged questions are preserved.');
    }

    public function action(Request $request, string $batch, CatalogueImports $imports): RedirectResponse
    {
        $batch = $imports->find($request->user(), $batch);
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'item_ids.*' => ['required', 'uuid', 'distinct'],
            'action' => ['required', 'in:promote,reject'],
            'from_item' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(array_keys(self::ITEM_STATUSES))],
        ]);
        $items = $batch->items()->whereIn('id', $data['item_ids'])->orderBy('position')->get();
        abort_unless($items->count() === count($data['item_ids']), 404);
        $errors = [];
        $failed = [];
        $count = 0;
        foreach ($items as $item) {
            try {
                if ($data['action'] === 'promote') {
                    $imports->promote($request->user(), $item);
                } else {
                    $imports->reject($request->user(), $item);
                }
                $count++;
            } catch (ValidationException $error) {
                $failed[] = $item->id;
                foreach (Arr::flatten($error->errors()) as $message) {
                    $errors['item_'.$item->id][] = 'Row '.$item->position.': '.$message;
                }
            }
        }
        $parameters = array_filter(Arr::only($data, ['page', 'status']), fn ($value): bool => $value !== null);
        $response = ($data['from_item'] ?? false) && $items->count() === 1
            ? redirect()->route('catalogue.imports.items.show', [$batch, $items->first()])
            : redirect()->route('catalogue.imports.show', ['batch' => $batch] + $parameters);
        if ($count > 0) {
            $response->with('status', $count.' '.Str::plural('question', $count).' '.($data['action'] === 'promote'
                ? 'added to your private catalogue. Open the catalogue preview to revise or submit for global review.'
                : 'rejected. The source record is preserved.'));
        }
        if ($errors !== []) {
            $response->withErrors($errors)->withInput(['item_ids' => $failed, 'action' => $data['action']]);
        }

        return $response;
    }

    public function template(Request $request, string $provider, CatalogueImports $imports, CatalogueProviderRegistry $registry): Response
    {
        $imports->authorize($request->user());
        $adapter = $registry->all()[$provider] ?? null;
        abort_unless($adapter instanceof FileCatalogueProvider, 404);
        $template = $adapter->template();

        return response($template['contents'], 200, [
            'Content-Type' => $template['content_type'],
            'Content-Disposition' => 'attachment; filename="'.$template['filename'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function preview(array $candidate): array
    {
        $preview = [
            'prompt' => $this->display($candidate['prompt'] ?? null),
            'answer_type' => $this->display($candidate['answer_type'] ?? null),
            'options' => [],
            'correct_option' => is_numeric($candidate['correct_option'] ?? null) ? (int) $candidate['correct_option'] : null,
            'exact_answer' => $this->display($candidate['exact_answer'] ?? null),
            'alternative_answers' => $this->display($candidate['alternative_answers'] ?? null),
            'fields' => [],
        ];
        foreach (is_array($candidate['options'] ?? null) ? $candidate['options'] : [] as $key => $option) {
            $preview['options'][$key] = $this->display($option);
        }
        foreach ([
            'category' => 'Category', 'subcategory' => 'Subcategory', 'tags' => 'Tags',
            'language' => 'Original language', 'difficulty' => 'Author difficulty',
            'audience_tags' => 'Intended audience', 'education_level' => 'Maximum education level',
            'country' => 'Country', 'geographic_relevance' => 'Geographical relevance',
            'source' => 'Source', 'supporting_references' => 'Supporting references',
            'licence' => 'Licence', 'copyright' => 'Copyright and attribution',
            'access' => 'Access', 'time_limit_seconds' => 'Answering time (seconds)',
            'recommended_correct_points' => 'Suggested correct points',
            'recommended_incorrect_penalty' => 'Suggested incorrect penalty',
            'valid_from' => 'Valid from', 'valid_until' => 'Valid until', 'review_on' => 'Review on',
        ] as $field => $label) {
            $value = $candidate[$field] ?? null;
            if (is_string($value) && $field === 'education_level') {
                $value = QuestionClassificationOptions::educationLevels()[$value] ?? $value;
            }
            if (is_string($value) && $field === 'country') {
                $value = QuestionClassificationOptions::countries()[$value] ?? $value;
            }
            $preview['fields'][$label] = $this->display($value);
        }

        return $preview;
    }

    private function display(mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return 'Unspecified';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value) && array_is_list($value) && count(array_filter($value, is_scalar(...))) === count($value)) {
            return implode(' · ', $value);
        }

        return $this->json($value);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    }
}
