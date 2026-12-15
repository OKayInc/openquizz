<?php

namespace App\Domain\Questions;

use App\Domain\Questions\Providers\FileQuestionSchema;
use App\Models\CatalogueImportItem;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CatalogueDuplicateCheck
{
    public function find(User $actor, array $input, bool $includeImports = false, int $limit = 20): array
    {
        $actor = User::findOrFail($actor->id);
        abort_unless(QuestionCatalogue::canBrowse($actor) && ! QuestionCatalogue::playing($actor), 403);
        Validator::make(['limit' => $limit], ['limit' => ['integer', 'min:1', 'max:50']])->validate();
        $candidate = FileQuestionSchema::normalize($input);
        $data = QuestionContent::validate($candidate);
        if ($data['answer_type'] === 'multiple_choice') {
            $prepared = [];
            foreach ($data['options'] as $position => $label) {
                if (trim($label ?? '') === '') {
                    throw ValidationException::withMessages(['question.options' => 'Duplicate checking requires text for every answer option. Compare graphics separately.']);
                }
                $prepared[$position] = ['label' => trim($label), 'image' => null, 'upload' => null];
            }
            QuestionContent::validateOptions($prepared, (int) $data['correct_option']);
        }
        $fingerprint = CatalogueTextIdentity::question($data);
        $versions = QuestionCatalogue::latestOwned($actor)->where('text_fingerprint', $fingerprint)
            ->withExists('media')->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)
            ->get(['id', 'catalogue_item_id', 'revision', 'status']);
        $items = $includeImports ? CatalogueImportItem::query()->where('user_id', $actor->id)
            ->whereNotNull('canonical_key')->where('text_fingerprint', $fingerprint)
            ->with('batch:id,provider_id')->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)
            ->get(['id', 'batch_id', 'position', 'status']) : collect();

        return [
            'comparison' => 'exact_text_and_answers', 'media_compared' => false,
            'catalogue_matches' => $versions->take($limit)->map(fn ($version): array => [
                'id' => $version->id, 'catalogue_item_id' => $version->catalogue_item_id,
                'revision' => $version->revision, 'status' => $version->status,
                'has_media' => (bool) $version->media_exists,
            ])->values()->all(),
            'import_matches' => $items->take($limit)->map(fn ($item): array => [
                'id' => $item->id, 'batch_id' => $item->batch_id, 'position' => $item->position,
                'status' => $item->status, 'provider_id' => $item->batch->provider_id,
            ])->values()->all(),
            'imports_checked' => $includeImports,
            'more_catalogue_matches' => $versions->count() > $limit,
            'more_import_matches' => $items->count() > $limit,
        ];
    }
}
