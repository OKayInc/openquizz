<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\Providers\OpenTdbProvider;
use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogueApiResources;
use App\Http\Support\CatalogueApiRequest;
use App\Models\CatalogueImportItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CatalogueImportController extends Controller
{
    private const BATCH_STATUSES = ['queued', 'running', 'waiting', 'complete', 'paused', 'failed'];

    private const ITEM_STATUSES = ['pending_review', 'pending_ai', 'invalid', 'duplicate', 'imported', 'rejected'];

    public function index(Request $request, CatalogueImports $imports): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, ['provider_id', 'status', 'page', 'per_page']), [
            'provider_id' => ['nullable', 'string', 'regex:/\A[a-z][a-z0-9_-]{0,49}\z/'],
            'status' => ['nullable', Rule::in(self::BATCH_STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $query = $imports->query($request->user());
        foreach (['provider_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, CatalogueApiResources::batch(...));
    }

    public function store(Request $request, CatalogueImports $imports): JsonResponse
    {
        $provider = Validator::make($request->all(), [
            'provider_id' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_-]{0,49}\z/'],
        ])->validate()['provider_id'];
        $submission = CatalogueApiRequest::submission($request);
        if (array_key_exists('file', $request->all())) {
            $data = Validator::make(CatalogueApiRequest::input($request, ['provider_id', 'file', 'submission_key']), [
                'file' => ['required', 'file', 'max:2048'],
            ])->validate();
            $batch = $imports->startFile($request->user(), $provider, $data['file'], ['submission_key' => $submission]);
        } elseif ($provider === 'json') {
            $data = Validator::make(CatalogueApiRequest::input($request, ['provider_id', 'questions', 'submission_key']), [
                'questions' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            ])->validate();
            $batch = $imports->startJson($request->user(), $data['questions'], ['submission_key' => $submission]);
        } elseif ($provider === 'opentdb') {
            $data = Validator::make(CatalogueApiRequest::input($request, [
                'provider_id', 'amount', 'category', 'difficulty', 'type', 'submission_key',
            ]), [
                'amount' => ['required', 'integer', 'min:1', 'max:1000'],
                'category' => ['nullable', 'integer', Rule::in(array_keys(OpenTdbProvider::categories()))],
                'difficulty' => ['nullable', 'in:easy,medium,hard'],
                'type' => ['nullable', 'in:multiple,boolean'],
            ])->validate();
            $batch = $imports->startRemote($request->user(), $provider, [...$data, 'submission_key' => $submission]);

            return response()->json(['data' => CatalogueApiResources::batch($batch)],
                in_array($batch->status, ['queued', 'running', 'waiting'], true) ? 202 : 200)
                ->header('Location', route('api.v1.imports.show', $batch->id));
        } else {
            throw ValidationException::withMessages(['file' => 'Upload a file for this provider, or use the JSON or OpenTDB request format.']);
        }

        return response()->json(['data' => CatalogueApiResources::batch($batch)], $batch->wasRecentlyCreated ? 201 : 200)
            ->header('Location', route('api.v1.imports.show', $batch->id));
    }

    public function show(Request $request, string $batch, CatalogueImports $imports): JsonResponse
    {
        CatalogueApiRequest::input($request, []);

        return response()->json(['data' => CatalogueApiResources::batch($imports->find($request->user(), $batch))]);
    }

    public function items(Request $request, string $batch, CatalogueImports $imports): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, ['status', 'page', 'per_page']), [
            'status' => ['nullable', Rule::in(self::ITEM_STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $query = $imports->find($request->user(), $batch)->items()->orderBy('id');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->paginate((int) ($filters['per_page'] ?? 25), ['*'], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, CatalogueApiResources::itemSummary(...));
    }

    public function item(Request $request, string $batch, string $item, CatalogueImports $imports): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $item = $this->itemFor($request, $batch, $item, $imports);

        return response()->json(['data' => CatalogueApiResources::itemDetail($item)]);
    }

    public function resume(Request $request, string $batch, CatalogueImports $imports): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $batch = $imports->resume($request->user(), $imports->find($request->user(), $batch));

        return response()->json(['data' => CatalogueApiResources::batch($batch)], 202)
            ->header('Location', route('api.v1.imports.show', $batch->id));
    }

    public function promote(Request $request, string $batch, string $item, CatalogueImports $imports): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $version = $imports->promote($request->user(), $this->itemFor($request, $batch, $item, $imports));

        return response()->json(['data' => CatalogueApiResources::versionReceipt($version)], $version->wasRecentlyCreated ? 201 : 200)
            ->header('Location', route('api.v1.catalogue.questions.show', $version->id));
    }

    public function reject(Request $request, string $batch, string $item, CatalogueImports $imports): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $item = $imports->reject($request->user(), $this->itemFor($request, $batch, $item, $imports));

        return response()->json(['data' => CatalogueApiResources::itemSummary($item)]);
    }

    private function itemFor(Request $request, string $batch, string $item, CatalogueImports $imports): CatalogueImportItem
    {
        return $imports->find($request->user(), $batch)->items()->findOrFail($item);
    }
}
