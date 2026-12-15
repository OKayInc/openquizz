<?php

namespace App\Http\Controllers;

use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueGenerationSchedules;
use App\Domain\Questions\QuestionCatalogue;
use App\Http\Resources\CatalogueGenerationResources;
use App\Http\Support\CatalogueGenerationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CatalogueGenerationController extends Controller
{
    public function index(Request $request, CatalogueGenerations $generations): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(CatalogueGenerationResources::STATUSES))],
        ]);
        $query = $generations->query($request->user())->select(CatalogueGenerationResources::LIST_COLUMNS);
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return response()->view('catalogue.generations.index', [
            'generations' => $query->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString(),
            'filters' => $filters, 'statuses' => CatalogueGenerationResources::STATUSES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, CatalogueAiSettings $settings): Response
    {
        return $this->form($request, $settings, false);
    }

    public function store(Request $request, CatalogueGenerations $generations): RedirectResponse
    {
        $input = $request->only([
            'provider_id', ...CatalogueGenerationRequest::BRIEF_FIELDS, 'submission_key',
        ]);
        $input['answer_types'] ??= [];
        $generation = $generations->start($request->user(), $input);

        return redirect()->route('catalogue.generations.show', $generation->id)
            ->with('status', 'Generation queued. Its questions will be staged privately for AI review.');
    }

    public function show(Request $request, string $generation, CatalogueGenerations $generations): Response
    {
        return response()->view('catalogue.generations.show', [
            'generation' => $generations->find($request->user(), $generation),
            'statuses' => CatalogueGenerationResources::STATUSES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function resume(Request $request, string $generation, CatalogueGenerations $generations): RedirectResponse
    {
        $generation = $generations->resume($request->user(), $generations->find($request->user(), $generation));

        return redirect()->route('catalogue.generations.show', $generation->id)
            ->with('status', 'Generation work resumed. Any saved provider result will be reused.');
    }

    public function cancel(Request $request, string $generation, CatalogueGenerations $generations): RedirectResponse
    {
        $generation = $generations->cancel($request->user(), $generations->find($request->user(), $generation));

        return redirect()->route('catalogue.generations.show', $generation->id)->with('status', 'Generation cancelled.');
    }

    public function schedules(Request $request, CatalogueGenerationSchedules $schedules): Response
    {
        return response()->view('catalogue.generations.schedules', [
            'schedules' => $schedules->query($request->user())->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function createSchedule(Request $request, CatalogueAiSettings $settings): Response
    {
        return $this->form($request, $settings, true);
    }

    public function storeSchedule(Request $request, CatalogueGenerationSchedules $schedules): RedirectResponse
    {
        $input = $request->only(['name', 'provider_id', 'interval_hours', 'active', 'submission_key']);
        $input['brief'] = $request->only(CatalogueGenerationRequest::BRIEF_FIELDS);
        $input['brief']['answer_types'] ??= [];
        $schedules->save($request->user(), null, $input);

        return redirect()->route('catalogue.generation-schedules.index')
            ->with('status', 'Generation schedule saved. Active schedules use the provider limits on every run.');
    }

    public function updateSchedule(Request $request, string $schedule, CatalogueGenerationSchedules $schedules): RedirectResponse
    {
        $schedules->save($request->user(), $schedules->find($request->user(), $schedule), $request->only(['name', 'interval_hours', 'active']));

        return redirect()->route('catalogue.generation-schedules.index')->with('status', 'Generation schedule updated.');
    }

    private function form(Request $request, CatalogueAiSettings $settings, bool $scheduled): Response
    {
        $actor = $request->user()->fresh();
        abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);

        return response()->view('catalogue.generations.create', [
            'providers' => $settings->descriptors($actor), 'scheduled' => $scheduled,
            'submissionKey' => (string) Str::uuid7(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
