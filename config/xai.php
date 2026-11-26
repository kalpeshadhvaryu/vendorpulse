<?php

return [
    'api_key' => env('XAI_API_KEY'),
    'base_url' => env('XAI_BASE_URL', 'https://api.x.ai/v1'),
    'model' => env('XAI_MODEL', 'grok-3-mini'),
    'timeout_seconds' => (int) env('XAI_TIMEOUT', 45),
    'max_tokens' => (int) env('XAI_MAX_TOKENS', 900),
];
