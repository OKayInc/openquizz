<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueGenerationSchedules;
use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogueApiResources;
use App\Http\Resources\CatalogueGenerationResources;
use App\Http\Support\CatalogueApiRequest;
use App\Http\Support\CatalogueGenerationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CatalogueGenerationController extends Controller
{
    public function index(Request $request, CatalogueGenerations $generations): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, ['provider_id', 'status', 'page', 'per_page']), [
            'provider_id' => ['nullable', 'string', 'regex:/\A[a-z][a-z0-9_-]{0,49}\z/'],
            'status' => ['nullable', Rule::in(array_keys(CatalogueGenerationResources::STATUSES))],
            ...$this->pageRules(),
        ])->validate();
        $query = $generations->query($request->user())->select(CatalogueGenerationResources::LIST_COLUMNS);
        foreach (['provider_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, CatalogueGenerationResources::receipt(...));
    }

    public function store(Request $request, CatalogueGenerations $generations): JsonResponse
    {
        $input = CatalogueApiRequest::input($request, [
            'provider_id', ...CatalogueGenerationRequest::BRIEF_FIELDS, 'submission_key',
        ]);
        $input['submission_key'] = CatalogueApiRequest::submission($request);
        $input['country'] ??= null;
        $generation = $generations->start($request->user(), $input, $request->attributes->get('catalogue_api_token'));

        return response()->json(['data' => CatalogueGenerationResources::receipt($generation)], $generation->wasRecentlyCreated ? 202 : 200)
            ->header('Location', route('api.v1.generations.show', $generation->id));
    }

    public function show(Request $request, string $generation, CatalogueGenerations $generations): JsonResponse
    {
        CatalogueApiRequest::input($request, []);

        return response()->json(['data' => CatalogueGenerationResources::detail($generations->find($request->user(), $generation))]);
    }

    public function resume(Request $request, string $generation, CatalogueGenerations $generations): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $generation = $generations->resume($request->user(), $generations->find($request->user(), $generation), $request->attributes->get('catalogue_api_token'));

        return response()->json(['data' => CatalogueGenerationResources::receipt($generation)], 202)
            ->header('Location', route('api.v1.generations.show', $generation->id));
    }

    public function cancel(Request $request, string $generation, CatalogueGenerations $generations): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $generation = $generations->cancel($request->user(), $generations->find($request->user(), $generation), $request->attributes->get('catalogue_api_token'));

        return response()->json(['data' => CatalogueGenerationResources::receipt($generation)]);
    }

    public function submitExternal(Request $request, CatalogueGenerations $generations): JsonResponse
    {
        $input = Validator::make(CatalogueApiRequest::input($request, ['questions', 'submission_key']), [
            'questions' => ['required', 'array', 'list', 'min:1', 'max:1000'],
        ])->validate();
        $key = CatalogueApiRequest::submission($request);
        $batch = $generations->submitExternal($request->user(), $input['questions'], $key, $request->attributes->get('catalogue_api_token'));

        return response()->json(['data' => CatalogueApiResources::batch($batch)], $batch->wasRecentlyCreated ? 201 : 200)
            ->header('Location', route('api.v1.imports.show', $batch->id));
    }

    public function scheduleIndex(Request $request, CatalogueGenerationSchedules $schedules): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, ['page', 'per_page']), $this->pageRules())->validate();
        $page = $schedules->query($request->user())->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, CatalogueGenerationResources::scheduleReceipt(...));
    }

    public function scheduleStore(Request $request, CatalogueGenerationSchedules $schedules): JsonResponse
    {
        $input = CatalogueApiRequest::input($request, ['name', 'provider_id', 'interval_hours', 'active', 'brief', 'submission_key']);
        $input['submission_key'] = CatalogueApiRequest::submission($request);
        $schedule = $schedules->save($request->user(), null, $input, $request->attributes->get('catalogue_api_token'));

        return response()->json(['data' => CatalogueGenerationResources::scheduleReceipt($schedule)], $schedule->wasRecentlyCreated ? 201 : 200)
            ->header('Location', route('api.v1.generation-schedules.show', $schedule->id));
    }

    public function scheduleShow(Request $request, string $schedule, CatalogueGenerationSchedules $schedules): JsonResponse
    {
        CatalogueApiRequest::input($request, []);

        return response()->json(['data' => CatalogueGenerationResources::scheduleDetail($schedules->find($request->user(), $schedule))]);
    }

    public function scheduleUpdate(Request $request, string $schedule, CatalogueGenerationSchedules $schedules): JsonResponse
    {
        $input = CatalogueApiRequest::input($request, ['name', 'interval_hours', 'active']);
        $schedule = $schedules->save($request->user(), $schedules->find($request->user(), $schedule), $input, $request->attributes->get('catalogue_api_token'));

        return response()->json(['data' => CatalogueGenerationResources::scheduleReceipt($schedule)]);
    }

    private function pageRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
