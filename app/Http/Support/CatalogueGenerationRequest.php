<?php

namespace App\Http\Support;

final class CatalogueGenerationRequest
{
    public const BRIEF_FIELDS = [
        'topic', 'amount', 'answer_types', 'category', 'subcategory', 'language',
        'difficulty', 'education_level', 'country', 'audience_tags',
        'geographic_relevance', 'reference_text', 'graphics', 'max_output_tokens',
    ];

    public const SETTINGS_FIELDS = [
        'enabled', 'model', 'api_key', 'clear_key', 'max_batch_size', 'max_output_tokens',
        'daily_request_limit', 'author_daily_request_limit', 'max_active_requests',
    ];
}
