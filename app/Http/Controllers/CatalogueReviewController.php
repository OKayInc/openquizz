<?php

namespace App\Http\Controllers;

use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\CatalogueReviewSettings;
use App\Domain\Questions\ManageCatalogue;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Questions\QuestionMedia;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CatalogueReviewController extends Controller
{
    public const STATUSES = [
        'awaiting_provider' => 'Ready to start',
        'queued' => 'Queued',
        'running' => 'Reviewing',
        'waiting' => 'Waiting for the provider',
        'processing' => 'Preparing the result',
        'paused' => 'Paused',
        'complete' => 'Needs your acceptance',
        'accepted' => 'Accepted into catalogue',
        'rejected' => 'Proposal rejected',
        'cancelled' => 'Cancelled',
        'failed' => 'Stopped with an error',
        'outcome_unknown' => 'Provider outcome unknown',
    ];

    public const CHECK_LABELS = [
        'accuracy' => 'Accuracy and answers',
        'question_type' => 'Question type',
        'category' => 'Classification and audience',
        'wording' => 'Wording and answer quality',
        'graphics' => 'Useful graphics',
        'scoring' => 'Points and penalties',
        'answering_time' => 'Answering time',
    ];

    public function index(Request $request, CatalogueReviews $reviews): Response
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(array_keys(self::STATUSES))]]);
        $query = $reviews->query($request->user());
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $this->page('catalogue.reviews.index', [
            'reviews' => $query->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString(),
            'filters' => $filters, 'statuses' => self::STATUSES,
        ]);
    }

    public function create(Request $request, CatalogueReviewSettings $settings): Response
    {
        $actor = $request->user()->fresh();
        abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);
        $input = $request->validate([
            'target_type' => ['nullable', 'required_with:target_id', Rule::in(['catalogue_version', 'import_item'])],
            'target_id' => ['nullable', 'required_with:target_type', 'uuid'],
        ]);
        $target = null;
        if (($input['target_type'] ?? null) === 'catalogue_version') {
            $version = CatalogueVersion::query()->whereHas('item', fn ($query) => $query->where('owner_id', $actor->id))
                ->findOrFail($input['target_id']);
            ManageCatalogue::authorizeEdit($actor, $version);
            abort_if($version->status === 'retired', 409, 'Restore the question before requesting a review.');
            $target = ['type' => 'catalogue_version', 'id' => $version->id, 'prompt' => $version->prompt,
                'url' => route('catalogue.show', $version)];
        } elseif (($input['target_type'] ?? null) === 'import_item') {
            $item = CatalogueImportItem::query()->where('user_id', $actor->id)->findOrFail($input['target_id']);
            abort_unless(in_array($item->status, ['pending_ai', 'pending_review', 'invalid'], true), 409,
                'Choose an active staged question, or review its catalogue version.');
            $prompt = $item->candidate['prompt'] ?? null;
            $target = ['type' => 'import_item', 'id' => $item->id,
                'prompt' => is_string($prompt) ? $prompt : 'Imported question',
                'url' => route('catalogue.imports.items.show', [$item->batch_id, $item->id])];
        }

        return $this->page('catalogue.reviews.create', [
            'target' => $target, 'providers' => $settings->descriptors($actor),
            'checkLabels' => self::CHECK_LABELS, 'submissionKey' => (string) Str::uuid7(),
        ]);
    }

    public function store(Request $request, CatalogueReviews $reviews): RedirectResponse
    {
        $input = $request->only(['target_type', 'target_id', 'provider_id', 'checks', 'reference_text', 'submission_key']);
        $input['checks'] ??= [];
        $review = $reviews->request($request->user(), null, $input);

        return redirect()->route('catalogue.reviews.show', $review->id)
            ->with('status', 'Review request saved. Start AI processing when you are ready.');
    }

    public function show(Request $request, string $review, CatalogueReviews $reviews, CatalogueReviewSettings $settings): Response
    {
        $review = $reviews->find($request->user(), $review);
        $item = $review->import_item_id === null ? null : CatalogueImportItem::query()
            ->where('user_id', $request->user()->id)->findOrFail($review->import_item_id);

        return $this->page('catalogue.reviews.show', [
            'review' => $review, 'detail' => $reviews->details($request->user(), $review),
            'provider' => $settings->descriptors($request->user())[$review->provider_id] ?? null,
            'version' => $this->version($request, $review->catalogue_version_id),
            'sourceUrl' => $item ? route('catalogue.imports.items.show', [$item->batch_id, $item->id])
                : route('catalogue.show', $review->catalogue_version_id),
            'statuses' => self::STATUSES, 'checkLabels' => self::CHECK_LABELS,
            'graphicSubmissionKey' => (string) Str::uuid7(),
        ]);
    }

    public function start(Request $request, string $review, CatalogueReviews $reviews): RedirectResponse
    {
        $review = $reviews->start($request->user(), $reviews->find($request->user(), $review));

        return redirect()->route('catalogue.reviews.show', $review->id)
            ->with('status', 'Review processing queued. Any saved provider result will be reused.');
    }

    public function cancel(Request $request, string $review, CatalogueReviews $reviews): RedirectResponse
    {
        $review = $reviews->cancel($request->user(), $reviews->find($request->user(), $review));

        return redirect()->route('catalogue.reviews.show', $review->id)
            ->with('status', $review->status === 'complete' ? 'Illustration processing cancelled.' : 'Review processing cancelled.');
    }

    public function edit(Request $request, string $review, CatalogueReviews $reviews): Response
    {
        $review = $reviews->find($request->user(), $review);
        $detail = $reviews->details($request->user(), $review);
        abort_unless($review->status === 'complete', 409, 'Open a completed review to inspect and accept its proposal.');
        abort_if($review->graphic_status === 'running', 409, 'Wait for the illustration call to finish before accepting this proposal.');
        $proposal = is_array($detail['proposal'] ?? null) ? $detail['proposal'] : [];
        $version = $this->version($request, $review->catalogue_version_id);
        $classificationSource = new CatalogueVersion;
        $classificationSource->forceFill([
            'country' => is_string($proposal['country'] ?? null) ? $proposal['country'] : null,
            'education_level' => is_string($proposal['education_level'] ?? null) ? $proposal['education_level'] : null,
            'audience_tags' => array_values(array_filter(is_array($proposal['audience_tags'] ?? null) ? $proposal['audience_tags'] : [], 'is_string')),
        ]);

        return $this->page('catalogue.reviews.edit', [
            'review' => $review, 'detail' => $detail, 'proposal' => $proposal, 'version' => $version,
            'classificationSource' => $classificationSource, 'submissionKey' => (string) Str::uuid7(),
            'checkLabels' => self::CHECK_LABELS,
        ]);
    }

    public function accept(Request $request, string $review, CatalogueReviews $reviews): RedirectResponse
    {
        $version = $reviews->accept($request->user(), $reviews->find($request->user(), $review), $request->all());

        return redirect()->route('catalogue.show', $version)
            ->with('status', 'Reviewed question saved privately. Global sharing remains a separate publication decision.');
    }

    public function reject(Request $request, string $review, CatalogueReviews $reviews): RedirectResponse
    {
        $review = $reviews->reject($request->user(), $reviews->find($request->user(), $review));

        return redirect()->route('catalogue.reviews.show', $review->id)
            ->with('status', 'Proposal rejected. The original question and source record are preserved.');
    }

    public function generateGraphic(Request $request, string $review, CatalogueReviews $reviews): RedirectResponse
    {
        $review = $reviews->generateGraphic($request->user(), $reviews->find($request->user(), $review),
            $request->only(['prompt', 'submission_key']));

        return redirect()->route('catalogue.reviews.show', $review->id)
            ->with('status', 'Illustration generation queued. Inspect the result before attaching it to the question.');
    }

    public function graphic(Request $request, string $review, CatalogueReviews $reviews): StreamedResponse
    {
        $review = $reviews->find($request->user(), $review);
        abort_unless($review->graphic_status === 'complete' && is_string($review->graphic_path) && is_string($review->graphic_mime), 404);

        return QuestionMedia::response($review->graphic_path, $review->graphic_mime);
    }

    private function version(Request $request, ?string $id): ?CatalogueVersion
    {
        return $id === null ? null : CatalogueVersion::query()->with('media')
            ->whereHas('item', fn ($query) => $query->where('owner_id', $request->user()->id))->findOrFail($id);
    }

    private function page(string $view, array $data): Response
    {
        return response()->view($view, $data)->withHeaders([
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
