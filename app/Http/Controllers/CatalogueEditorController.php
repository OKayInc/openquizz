<?php

namespace App\Http\Controllers;

use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Models\CatalogueVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class CatalogueEditorController extends Controller
{
    public function create(Request $request): Response
    {
        abort_unless(QuestionCatalogue::canBrowse($request->user()), 403);
        $request->validate(['translation_of_id' => ['prohibited']], [
            'translation_of_id.prohibited' => 'Translation links are no longer supported. Reload the editor and save the question again.',
        ]);

        return $this->form();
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

        return $this->form($version);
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

    private function form(?CatalogueVersion $version = null): Response
    {
        return response()->view('catalogue.form', [
            'version' => $version?->load('media'),
            'fingerprint' => $version ? ManageCatalogue::fingerprint($version) : null,
            'submissionKey' => (string) Str::uuid7(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
