<?php

return [
    // Server-to-server clients normally omit Origin. Browser clients must use one of these exact origins.
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CATALOGUE_MCP_ALLOWED_ORIGINS', 'https://chatgpt.com'))))),
    'max_request_bytes' => 524288,
];
