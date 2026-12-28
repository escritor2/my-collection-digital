<?php

return [
    // URL base do Scriptorium, sem barra final. Ex.: https://scriptorium.exemplo.com
    'base_url' => rtrim((string) env('SCRIPTORIUM_BASE_URL', ''), '/'),
    // Chave de integração enviada no header X-Acervo-Key. Só no servidor, nunca no front.
    'api_key' => env('SCRIPTORIUM_API_KEY'),
    'timeout' => (int) env('SCRIPTORIUM_TIMEOUT', 20),
    // Código de ligação de conta: validade em minutos.
    'link_code_ttl_minutes' => (int) env('SCRIPTORIUM_LINK_CODE_TTL', 15),
    // Quantos capítulos lidos entram no contexto da IA anti-spoiler (os mais recentes).
    'ai_max_chapters' => (int) env('SCRIPTORIUM_AI_MAX_CHAPTERS', 5),
    'ai_max_chars' => (int) env('SCRIPTORIUM_AI_MAX_CHARS', 24000),
];
