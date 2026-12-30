<?php

return [
    'auto_register' => env('INVENTORY_AUTO_REGISTER', false),
    'provider' => env('INVENTORY_AI_PROVIDER', 'codex_app_server'),
    'node' => env('INVENTORY_NODE', 'node'),
    'codex_executable' => env('INVENTORY_CODEX_EXECUTABLE'),
    'model' => env('INVENTORY_CODEX_MODEL'),
    'openai_api_key' => env('OPENAI_API_KEY'),
    'openai_model' => env('INVENTORY_OPENAI_MODEL', 'gpt-6.1-terra'),
    'timeout' => 120,
];
