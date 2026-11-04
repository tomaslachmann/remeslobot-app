<?php

/*
 * Jazykový model za portem App\Domain\Ai\Model. Výměna modelu je jen změna této konfigurace
 * (spec #1, příběh 158); kód ani prompty se nemění a eval sada běží proti tomu, co je tady.
 */

return [

    // Výchozí Claude přes Anthropic; fake je určený pro testy bez sítě.
    'driver' => env('AI_DRIVER', 'anthropic'),

    // ID modelu u poskytovatele, který je zvolený ovladačem.
    'model' => env('AI_MODEL', 'claude-haiku-5-5'),

    // Výchozí strop výstupních tokenů jednoho volání.
    // Haiku 5.5 přemýšlí ve výchozím stavu a přemýšlení se počítá do limitu.
    'max_tokens' => (int) env('AI_MAX_TOKENS', 8192),

    // Výchozí úsilí modelu (`low`, `medium`, `high`, `xhigh`, `max`) pro prompt, který vlastní
    // nemá; prázdné = výchozí hodnota modelu. S neznámou hodnotou aplikace nenastartuje
    // (kontrola režimů při startu, #345).
    'effort' => env('AI_EFFORT') ?: null,

    // Úložiště obrázků, které jdou modelu (`Image::$ref`). Překladač je načte až při odeslání;
    // do záznamu volání jde jen odkaz a otisk.
    'images' => [
        'disk' => env('AI_IMAGES_DISK', 'local'),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        // Volitelná základní URL; výchozí je https://api.anthropic.com.
        'base_url' => env('AI_ANTHROPIC_BASE_URL') ?: null,
        // Sekundy: celé volání včetně opakování a streamu, navázání spojení a ticho ve streamu.
        'timeout' => (int) env('AI_ANTHROPIC_TIMEOUT', 60),
        'connect_timeout' => (int) env('AI_ANTHROPIC_CONNECT_TIMEOUT', 5),
        'read_timeout' => (int) env('AI_ANTHROPIC_READ_TIMEOUT', 30),
        'max_retries' => (int) env('AI_ANTHROPIC_MAX_RETRIES', 2),
    ],

    // Eval přes Azure Responses: model je ID rodiny, deployment je jméno nasazení na Azure.
    'azure' => [
        'api_key' => env('AZURE_OPENAI_API_KEY'),
        'endpoint' => env('AZURE_OPENAI_ENDPOINT'),
        'deployment' => env('AZURE_OPENAI_DEPLOYMENT'),
        'timeout' => (int) env('AI_AZURE_TIMEOUT', 60),
        'connect_timeout' => (int) env('AI_AZURE_CONNECT_TIMEOUT', 5),
        'read_timeout' => (int) env('AI_AZURE_READ_TIMEOUT', 30),
        'max_retries' => (int) env('AI_AZURE_MAX_RETRIES', 2),
    ],

    'mistral' => [
        'api_key' => env('MISTRAL_API_KEY'),
        'timeout' => (int) env('AI_MISTRAL_TIMEOUT', 60),
        'connect_timeout' => (int) env('AI_MISTRAL_CONNECT_TIMEOUT', 5),
        'read_timeout' => (int) env('AI_MISTRAL_READ_TIMEOUT', 30),
        'max_retries' => (int) env('AI_MISTRAL_MAX_RETRIES', 2),
    ],

    // Záznam volání modelu: obsahuje vstup a výstup (osobní údaje), proto krátká retence,
    // nejvýš 30 dní (ADR 0035, 0040). Datum vzniku i konec retence počítá databáze; delší
    // retenci odmítne a chyba zápisu se nahlásí.
    'calls' => [
        'retention_days' => (int) env('AI_CALLS_RETENTION_DAYS', 30),
    ],

    // USD za milion tokenů; https://platform.claude.com/docs/en/about-claude/pricing
    // `long_prompt`: nad `above_tokens` tokenů promptu (vstup včetně cache) platí pro celé volání vyšší sazba.
    'prices' => [
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write_5m' => 0.125, 'cache_write_1h' => 0.20,
            'long_prompt' => ['above_tokens' => 100_000, 'prices' => ['input' => 0.50, 'output' => 2.50, 'cache_read' => 0.05, 'cache_write_5m' => 0.625, 'cache_write_1h' => 1.00]]],
        'claude-sonnet-5-5' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write_5m' => 2.50, 'cache_write_1h' => 4.0],
    ],

    'evals' => [
        'cases' => base_path('evals/cases'),
        'reports' => storage_path('app/evals'),
        // Jediná databáze, nad kterou `evals:run` smí běžet (firmy běhů v ní zůstávají).
        'database' => env('EVALS_DATABASE', 'remeslobot_evals'),
    ],

];
