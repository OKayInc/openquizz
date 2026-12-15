<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Questions\CatalogueDuplicateCheck;
use App\Domain\Questions\CatalogueReviews;
use App\Http\Controllers\Controller;
use App\Http\Resources\CatalogueApiResources;
use App\Http\Support\CatalogueApiRequest;
use App\Models\CatalogueReviewRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class CatalogueActionsController extends Controller
{
    public function duplicates(Request $request, CatalogueDuplicateCheck $duplicates): JsonResponse
    {
        $data = Validator::make(CatalogueApiRequest::input($request, ['question', 'limit']), [
            'question' => ['required', 'array'],
            'limit' => ['sometimes', 'required', 'integer', 'min:1', 'max:50'],
        ])->validate();

        return response()->json(['data' => $duplicates->find($request->user(), $data['question'],
            $request->attributes->get('catalogue_api_token')->permits('imports:read'), (int) ($data['limit'] ?? 20))]);
    }

    public function requestReview(Request $request, CatalogueReviews $reviews): JsonResponse
    {
        $data = CatalogueApiRequest::input($request, ['target_type', 'target_id', 'checks', 'submission_key']);
        $data['submission_key'] = CatalogueApiRequest::submission($request);
        $review = $reviews->request($request->user(), $request->attributes->get('catalogue_api_token'), $data);

        return response()->json(['data' => CatalogueReviews::receipt($review)], $review->wasRecentlyCreated ? 202 : 200)
            ->header('Location', route('api.v1.review-requests.show', $review->id));
    }

    public function reviews(Request $request): JsonResponse
    {
        $filters = Validator::make(CatalogueApiRequest::input($request, ['page', 'per_page']), [
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $page = CatalogueReviewRequest::query()->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1))->appends($filters);

        return CatalogueApiResources::page($page, CatalogueReviews::receipt(...));
    }

    public function review(Request $request, string $review): JsonResponse
    {
        CatalogueApiRequest::input($request, []);
        $review = CatalogueReviewRequest::query()->where('user_id', $request->user()->id)->findOrFail($review);

        return response()->json(['data' => CatalogueReviews::receipt($review)]);
    }
}
