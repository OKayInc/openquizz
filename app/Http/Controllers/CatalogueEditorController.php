<?php

namespace App\Http\Controllers;

use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class CatalogueEditorController extends Controller
{
    public function create(Request $request): Response
    {
        abort_unless(QuestionCatalogue::canBrowse($request->user()), 403);
        $data = $request->validate(['translation_of_id' => ['nullable', 'uuid']]);
        if (isset($data['translation_of_id'])) {
            abort_unless(QuestionCatalogue::latestOwned($request->user())->where('catalogue_item_id', $data['translation_of_id'])->exists(), 404);
        }

        return $this->form($request);
    }

    public function store(Request $request, ManageCatalogue $catalogue): RedirectResponse
    {
        $version = $catalogue->save($request->user(), null, $request->all());

        return redirect()->route('catalogue.show', $version)
            ->with('status', 'Question saved privately. Review the preview before sharing it.');
    }

    public function edit(Request $request, CatalogueVersion $version): Response
    {
        ManageCatalogue::authorizeEdit($request->user(), $version);

        return $this->form($request, $version);
    }

    public function update(Request $request, CatalogueVersion $version, ManageCatalogue $catalogue): RedirectResponse
    {
        $saved = $catalogue->save($request->user(), $version, $request->all());

        return redirect()->route('catalogue.show', $saved)
            ->with('status', 'A private revision has been saved. Previous versions and event copies are preserved.');
    }

    public function duplicate(Request $request, CatalogueVersion $version, ManageCatalogue $catalogue): RedirectResponse
    {
        $data = $request->validate(['submission_key' => ['required', 'uuid']]);
        $copy = $catalogue->duplicate($request->user(), $version, $data['submission_key']);

        return redirect()->route('catalogue.questions.edit', $copy)
            ->with('status', 'An independent private copy has been added to your catalogue.');
    }

    public function retire(Request $request, CatalogueVersion $version, ManageCatalogue $catalogue): RedirectResponse
    {
        $catalogue->retire($request->user(), $version);

        return redirect()->route('catalogue.index')->with('status', 'Question retired. Its history and existing event copies are preserved.');
    }

    public function bulk(Request $request, ManageCatalogue $catalogue): RedirectResponse
    {
        $data = $request->validate([
            'version_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'version_ids.*' => ['required', 'uuid', 'distinct'],
            'action' => ['required', 'in:submit,duplicate,retire'],
            'submission_key' => ['required', 'uuid'],
        ]);
        $count = $catalogue->bulk($request->user(), $data['version_ids'], $data['action'], $data['submission_key']);
        $message = match ($data['action']) {
            'submit' => 'submitted for global review',
            'duplicate' => 'copied privately',
            'retire' => 'retired',
        };

        return redirect()->route('catalogue.index')->with('status', $count.' '.Str::plural('question', $count).' '.$message.'.');
    }

    public function translations(Request $request): JsonResponse
    {
        abort_unless(QuestionCatalogue::canBrowse($request->user()), 403);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'exclude_item_id' => ['nullable', 'uuid'],
        ]);
        $query = QuestionCatalogue::latestOwned($request->user());
        if (isset($data['exclude_item_id'])) {
            $query->where('catalogue_item_id', '!=', $data['exclude_item_id']);
        }
        if (isset($data['q'])) {
            $query->whereLike('prompt', '%'.$data['q'].'%');
        }
        $results = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate(20, ['id', 'catalogue_item_id', 'prompt', 'language']);

        return response()->json([
            'results' => $results->getCollection()->map(fn (CatalogueVersion $version) => [
                'id' => $version->catalogue_item_id,
                'label' => Str::limit($version->prompt, 140).' · '.($version->language ?? 'Language unspecified'),
            ]),
            'next_page' => $results->hasMorePages() ? $results->currentPage() + 1 : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function form(Request $request, ?CatalogueVersion $version = null): Response
    {
        $relation = old('translation_of_id', $request->input('translation_of_id', $version?->translation_of_id));
        $translation = is_string($relation) && Str::isUuid($relation)
            ? QuestionCatalogue::latestOwned($request->user())->where('catalogue_item_id', $relation)
                ->first(['id', 'catalogue_item_id', 'prompt', 'language'])
            : null;

        return response()->view('catalogue.form', [
            'version' => $version?->load('media'),
            'fingerprint' => $version ? ManageCatalogue::fingerprint($version) : null,
            'submissionKey' => (string) Str::uuid7(),
            'translation' => $translation,
        ])->header('Cache-Control', 'private, no-store');
    }
}
