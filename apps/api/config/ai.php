<?php

/*
 * Jazykový model za portem App\Domain\Ai\Model. Výměna modelu je jen změna této konfigurace
 * (spec #1, příběh 158); kód ani prompty se nemění a eval sada běží proti tomu, co je tady.
 */

return [

    // Jméno ovladače (registr `Drivers`): `bedrock` = Claude přes Amazon Bedrock, `fake` = pevné
    // odpovědi pro testy (žádná síť).
    'driver' => env('AI_DRIVER', 'bedrock'),

    // ID modelu u poskytovatele. Výchozí je Claude Haiku 5.5 přes geografický profil EU
    // (`eu.` = zpracování jen v regionech EU, ADR navržený 0026).
    'model' => env('AI_MODEL', 'eu.anthropic.claude-haiku-5-5'),

    // Výchozí strop výstupních tokenů jednoho volání.
    // Haiku 5.5 přemýšlí ve výchozím stavu a přemýšlení se počítá do limitu.
    'max_tokens' => (int) env('AI_MAX_TOKENS', 8192),

    // Výchozí úsilí modelu (`low`, `medium`, `high`, `xhigh`, `max`) pro prompt, který vlastní
    // nemá; prázdné = výchozí hodnota modelu. Neznámá hodnota = každé volání selže.
    'effort' => env('AI_EFFORT') ?: null,

    // Úložiště obrázků, které jdou modelu (`Image::$ref`). Překladač je načte až při odeslání;
    // do záznamu volání jde jen odkaz a otisk.
    'images' => [
        'disk' => env('AI_IMAGES_DISK', 'local'),
    ],

    'bedrock' => [
        // Region, ze kterého se volá. Profil `eu.` z eu-central-1 zpracovává jen v EU.
        'region' => env('AI_BEDROCK_REGION', 'eu-central-1'),

        // Bedrock API klíč (posílá se jako bearer token).
        'api_key' => env('AWS_BEARER_TOKEN_BEDROCK'),

        // Prázdné = endpoint Messages API na bedrock-runtime v daném regionu.
        'base_url' => env('AI_BEDROCK_BASE_URL') ?: null,

        // Sekundy: celé volání, navázání spojení a nejdelší ticho ve streamu odpovědi.
        'timeout' => (int) env('AI_BEDROCK_TIMEOUT', 60),
        'connect_timeout' => (int) env('AI_BEDROCK_CONNECT_TIMEOUT', 5),
        'read_timeout' => (int) env('AI_BEDROCK_READ_TIMEOUT', 30),
        'max_retries' => (int) env('AI_BEDROCK_MAX_RETRIES', 2),
    ],

    // Záznam volání modelu: obsahuje vstup a výstup (osobní údaje), proto krátká retence,
    // nejvýš 30 dní (ADR 0035, 0040). Datum vzniku i konec retence počítá databáze; delší
    // retenci odmítne a chyba zápisu se nahlásí.
    'calls' => [
        'retention_days' => (int) env('AI_CALLS_RETENTION_DAYS', 30),
    ],

    // Ceník v USD za milion tokenů podle ID modelu (z něj `cost_microusd` v záznamu volání;
    // rozpočet z něj zatím nikdo nepočítá). Základ je ceník Anthropicu; regionální a geografické profily Bedrocku
    // mají proti globálním příplatek 10 %, ten je už v cenách. Čtení z cache stojí 0,1× vstupu,
    // u Sonnetu 5.5 jen 0,05× (Bedrock od 7. 10. 2026); zápis do krátké cache 1,25× vstupu,
    // do hodinové 2× vstupu (návrh §1.6, #135).
    // Haiku 5.5 nad 100 000 tokenů promptu stojí víc; to ceník nezná a počítá základní cenu.
    // Ověřeno 2. 11. 2026. Model mimo ceník se zaznamená bez ceny.
    'prices' => [
        'eu.anthropic.claude-haiku-5-5' => ['input' => 0.11, 'output' => 0.55, 'cache_read' => 0.011, 'cache_write_5m' => 0.1375, 'cache_write_1h' => 0.22],
        'eu.anthropic.claude-sonnet-5-5' => ['input' => 2.2, 'output' => 11.0, 'cache_read' => 0.11, 'cache_write_5m' => 2.75, 'cache_write_1h' => 4.4],
    ],

    'evals' => [
        'cases' => base_path('evals/cases'),
        'reports' => storage_path('app/evals'),
    ],

];
