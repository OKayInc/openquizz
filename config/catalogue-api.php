<?php

return [
    'default_requests_per_minute' => (int) env('CATALOGUE_API_REQUESTS_PER_MINUTE', 60),
    'owner_requests_per_minute' => (int) env('CATALOGUE_API_OWNER_REQUESTS_PER_MINUTE', 120),
    'ip_requests_per_minute' => (int) env('CATALOGUE_API_IP_REQUESTS_PER_MINUTE', 300),
];
