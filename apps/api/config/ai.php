<?php

/*
 * Jazykový model za portem App\Domain\Ai\Model. Výměna modelu je jen změna této konfigurace
 * (spec #1, příběh 158); kód ani prompty se nemění a eval sada běží proti tomu, co je tady.
 */

return [

    // `bedrock` = Claude přes Amazon Bedrock, `fake` = pevné odpovědi pro testy (žádná síť).
    'driver' => env('AI_DRIVER', 'bedrock'),

    // ID modelu u poskytovatele. Výchozí je Claude Haiku 5.5 přes geografický profil EU
    // (`eu.` = zpracování jen v regionech EU, ADR navržený 0026).
    'model' => env('AI_MODEL', 'eu.anthropic.claude-haiku-5-5'),

    // Výchozí strop výstupních tokenů jednoho volání.
    // Haiku 5.5 přemýšlí ve výchozím stavu a přemýšlení se počítá do limitu.
    'max_tokens' => (int) env('AI_MAX_TOKENS', 8192),

    // Úsilí modelu (`low`, `medium`, `high`, …); prázdné = výchozí hodnota modelu.
    'effort' => env('AI_EFFORT') ?: null,

    'bedrock' => [
        // Region, ze kterého se volá. Profil `eu.` z eu-central-1 zpracovává jen v EU.
        'region' => env('AI_BEDROCK_REGION', 'eu-central-1'),

        // Bedrock API klíč (posílá se jako bearer token).
        'api_key' => env('AWS_BEARER_TOKEN_BEDROCK'),

        // Prázdné = Messages API na bedrock-runtime v daném regionu.
        'base_url' => env('AI_BEDROCK_BASE_URL') ?: null,

        'timeout' => (int) env('AI_BEDROCK_TIMEOUT', 60),
        'connect_timeout' => (int) env('AI_BEDROCK_CONNECT_TIMEOUT', 5),
        'max_retries' => (int) env('AI_BEDROCK_MAX_RETRIES', 2),
    ],

    // Záznam volání modelu: obsahuje vstup a výstup (osobní údaje), proto krátká retence,
    // nejvýš 30 dní (ADR 0035, 0040). Strop hlídá databáze: záznam s delší retencí odmítne
    // a chyba zápisu se nahlásí.
    'calls' => [
        'retention_days' => (int) env('AI_CALLS_RETENTION_DAYS', 30),
    ],

    // Ceník v USD za milion tokenů podle ID modelu. Regionální a geografické profily Bedrocku
    // mají proti globálním příplatek 10 %, ten je už v cenách. Model mimo ceník se zaznamená bez ceny.
    'prices' => [
        'eu.anthropic.claude-haiku-5-5' => ['input' => 0.11, 'output' => 0.55, 'cache_read' => 0.011, 'cache_write' => 0.1375],
        'eu.anthropic.claude-sonnet-5-5' => ['input' => 2.2, 'output' => 11.0, 'cache_read' => 0.22, 'cache_write' => 2.75],
    ],

    'evals' => [
        'cases' => base_path('evals/cases'),
        'reports' => storage_path('app/evals'),
    ],

];
