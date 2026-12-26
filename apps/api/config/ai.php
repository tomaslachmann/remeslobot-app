<?php

use App\Domain\Assistant\AssistantMode;

/*
 * Jazykový model za portem App\Domain\Ai\Model. Výměna modelu je jen změna této konfigurace
 * (spec #1, příběh 158); kód ani prompty se nemění a eval sada běží proti tomu, co je tady.
 */

// Sonnet 5.5 u zvoleného ovladače (tah řemeslníka a zákazníka, věta o změnách, karanténa). ID modelu patří poskytovateli: ovladač
// bez řádku dostane `null` a úloha jede na `ai.model`, jinak by každé její volání selhalo.
$driverSonnet = ['anthropic' => 'claude-sonnet-5-5'][env('AI_DRIVER', 'anthropic')] ?? null;

// Režimy, jejichž tah běží ve výchozím stavu na Sonnetu (`$driverSonnet`).
$sonnetModes = [AssistantMode::Tradesman, AssistantMode::Customer];

return [

    // Výchozí Claude přes Anthropic; fake je určený pro testy bez sítě.
    'driver' => env('AI_DRIVER', 'anthropic'),

    // ID modelu u poskytovatele, který je zvolený ovladačem.
    'model' => env('AI_MODEL', 'claude-haiku-5-5'),

    // Model tahu v režimu: ID modelu u zvoleného ovladače, `AI_<REŽIM>_MODEL` ho přebije. Výchozí je Sonnet
    // 5.5 u tahů řemeslníka a zákazníka (zakladatel 3. 12. 2026 u zákazníka: „prepni na sonnet“; 5. 12. 2026
    // u řemeslníka: „nejdriv zkus.   haiku s. premyslenim - kdyztak sonnet“ a po živé zkoušce volba „Přepnout
    // na Sonnet (Doporučeno)“: Haiku, i s přemýšlením, nespojilo „Ta Korunní, to je paní Horáková“ se zákaznicí
    // zakázky, Sonnet s přemýšlením ano napoprvé). Ostatní režimy a ovladač bez Sonnetu jedou na `ai.model`.
    // Přemýšlení a úsilí dál určuje režim a kombinaci, kterou model režimu neumí, odmítne start aplikace.
    // Volání stranou (kontrola tvrzení, tvary jmen, kontrola odpovědi) zůstávají na `ai.model`.
    // Sestaveno z výčtu režimů, ať má klíč každý režim; při načtení stačí autoloader, aplikace ne.
    'modes' => array_combine(
        array_map(fn (AssistantMode $mode): string => $mode->value, AssistantMode::cases()),
        array_map(fn (AssistantMode $mode): array => ['model' => env($mode->envPrefix().'_MODEL') ?: (in_array($mode, $sonnetModes, true) ? $driverSonnet : null)], AssistantMode::cases()),
    ),

    // Výchozí strop výstupních tokenů jednoho volání.
    // Haiku 5.5 přemýšlí ve výchozím stavu a přemýšlení se počítá do limitu.
    'max_tokens' => (int) env('AI_MAX_TOKENS', 8192),

    // Výchozí úsilí modelu (`low`, `medium`, `high`, `xhigh`, `max`) pro prompt, který vlastní
    // nemá; prázdné = výchozí hodnota modelu. S neznámou hodnotou aplikace nenastartuje
    // (kontrola režimů při startu, #345).
    'effort' => env('AI_EFFORT') ?: null,

    // Věta o změnách od Minule z tahu `tradesman` (#461): připravuje se předem, po nové věci
    // v rozhovoru a při otevření aplikace se zastaralou větou. Vypnutá příprava = jen věta z kódu
    // (testy ji vypínají, ať job nevolá model mimo jejich odpovědi; testy přípravy ji zapnou).
    'change_sentence' => [
        'prepare' => (bool) env('AI_CHANGE_SENTENCE', true),
        // Výchozí model věty vybral zakladatel 5. 11. 2026 („Sonnet, low (Recommended)“, #461,
        // docs/research/07-model-vety-o-zmenach.md). Jde změnit bez změny kódu; prázdné = výchozí.
        // ID modelu patří poskytovateli: výchozí je tabulka podle ovladače, ovladač bez řádku
        // (`null`) jede na `ai.model`, jinak by každá věta selhala a tiše zůstala věta z kódu.
        // Přemýšlení: `off`, `minimal`, `adaptive`; kombinaci, kterou model neumí, odmítne start aplikace.
        'model' => env('AI_CHANGE_SENTENCE_MODEL') ?: $driverSonnet,
        'thinking' => env('AI_CHANGE_SENTENCE_THINKING') ?: 'adaptive',
        'effort' => env('AI_CHANGE_SENTENCE_EFFORT') ?: 'low',
    ],

    // Ceník z fotky staré faktury nebo nabídky (#63): samostatné volání bez nástrojů se strukturovaným výstupem. Výchozí
    // Sonnet podle docs/fable/system-nad-agentem.md §1.6, ovladač bez něj jede na `ai.model`; opis, ne úvaha.
    'price_photos' => [
        'model' => env('AI_PRICE_PHOTOS_MODEL') ?: $driverSonnet,
        'thinking' => env('AI_PRICE_PHOTOS_THINKING') ?: 'minimal',
        'effort' => env('AI_PRICE_PHOTOS_EFFORT') ?: 'low',
    ],

    // Shrnutí dlouhého rozhovoru (#807): po 30 záznamech od posledního shrnutí, job na pozadí.
    // Vypnuté = žádné nové shrnutí a tah bere jen okno posledních záznamů (testy ho vypínají, ať
    // job nevolá model mimo jejich odpovědi). Model a jeho nastavení jsou zatím společné s `change_sentence`.
    'conversation_summary' => [
        'enabled' => (bool) env('AI_CONVERSATION_SUMMARY', true),
    ],

    // Karanténa mailu, SMS a sdílení (#105, návrh §5): samostatné volání bez nástrojů a bez dat firmy,
    // které zprávu přečte, než na ni odpoví tah. Vypnout nejde; testy ji mají za portem bez modelu.
    // Model podle návrhu (§1.6: karanténa mailu, SMS a sdílení na Sonnetu 5.5); ovladač bez řádku
    // jede na `ai.model`. Přemýšlení `off`, `minimal` nebo `adaptive` (výchozí hodnota portu), úsilí
    // prázdné = `AI_EFFORT`; kombinaci, kterou model neumí, odmítne start aplikace. Nastavení změří eval.
    'quarantine' => [
        'model' => env('AI_QUARANTINE_MODEL') ?: $driverSonnet,
        'thinking' => env('AI_QUARANTINE_THINKING') ?: 'adaptive',
        'effort' => env('AI_QUARANTINE_EFFORT') ?: null,
    ],

    // Denní kurz USD z ČNB pro převod útraty na koruny (#1117, rozhodnutí zakladatele 16. 11. 2026:
    // „Denní kurz ČNB“). Veřejné API bez klíče; odchozí HTTPS na api.cnb.cz je nárok na server (#119).
    'exchange_rate' => [
        'cnb' => [
            'base_url' => env('AI_CNB_BASE_URL', 'https://api.cnb.cz/cnbapi/'),
            // Sekundy. Stahuje plánovaná úloha, nikdo na ni nečeká.
            'connect_timeout' => (int) env('AI_CNB_CONNECT_TIMEOUT', 5),
            'timeout' => (int) env('AI_CNB_TIMEOUT', 15),
        ],
        // Pásmo věrohodnosti kurzu v korunách za USD (návrh §1.6 počítá s 21,8–23,5). Uložený kurz
        // aplikace už nezmění, proto se kurz mimo pásmo neuloží a jde do alarmu.
        'crowns_per_usd' => [
            'min' => (int) env('AI_USD_RATE_MIN_CROWNS', 10),
            'max' => (int) env('AI_USD_RATE_MAX_CROWNS', 60),
        ],
        // Lístek starší o víc dní, než kolik je tady, se neuloží: ČNB vrací poslední lístek před
        // dotazovaným dnem a nejdelší pauza (Vánoce) je pár dní.
        'max_age_days' => (int) env('AI_USD_RATE_MAX_AGE_DAYS', 7),
    ],

    // Stropy útraty firmy za model v korunách za kalendářní měsíc v pásmu firmy (návrh §1.6, K6,
    // #1118): útrata firmy po dnech převedená denním kurzem ČNB. Od měkkého stropu kód degraduje
    // (ADR 0042), od tvrdého je firma v úsporném režimu s důvodem `hard_cap`.
    'spending_caps' => [
        'soft_crowns' => (int) env('AI_SPENDING_CAP_SOFT_CROWNS', 100),
        'hard_crowns' => (int) env('AI_SPENDING_CAP_HARD_CROWNS', 300),
    ],

    // Úložiště obrázků, které jdou modelu (`Image::$ref`). Překladač je načte až při odeslání;
    // do záznamu volání jde jen odkaz a otisk. Výchozí je kořen úložiště souborů: odkaz dává
    // `Files::image()` (#504).
    'images' => [
        'disk' => env('AI_IMAGES_DISK', 'files'),
    ],

    // Čtení účtenky z fotky (#504): samostatné volání bez nástrojů se strukturovaným výstupem. Prázdný
    // model = `ai.model`. Přemýšlení `minimal` a úsilí `low`: opis údajů z fotky, ne úvaha; vlastní
    // úsilí, aby ho `AI_EFFORT` nad `high` nerozbilo (Haiku bez přemýšlení víc neumí). Nastavení změří eval.
    'receipts' => [
        'model' => env('AI_RECEIPTS_MODEL') ?: null,
        'thinking' => env('AI_RECEIPTS_THINKING') ?: 'minimal',
        'effort' => env('AI_RECEIPTS_EFFORT') ?: 'low',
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
    // `cache_write_short` a `cache_write_long`: zápis do krátké a dlouhé cache (`CacheLifetime`);
    // na životnosti a kolonky providera je převádí jeho překladač (#754).
    'prices' => [
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01, 'cache_write_short' => 0.125, 'cache_write_long' => 0.20,
            'long_prompt' => ['above_tokens' => 100_000, 'prices' => ['input' => 0.50, 'output' => 2.50, 'cache_read' => 0.05, 'cache_write_short' => 0.625, 'cache_write_long' => 1.00]]],
        'claude-opus-5-5' => ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write_short' => 5.0, 'cache_write_long' => 8.0],
        'claude-sonnet-5-5' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write_short' => 2.50, 'cache_write_long' => 4.0],
        // Mistral Small 4: EU regional inference = standardní sazba × 1,1 (ověřeno 4. 11. 2026).
        // https://docs.mistral.ai/inference/pricing ; https://docs.mistral.ai/inference/regional-inference
        // Chat Completions nevykazuje zvláštní zápisy do cache; pro případné budoucí použití
        // obou kolonek je zatím konzervativní základní sazba vstupu, nikoli publikovaný ceník zápisu.
        'mistral-small-2603' => ['input' => 0.165, 'output' => 0.66, 'cache_read' => 0.0165, 'cache_write_short' => 0.165, 'cache_write_long' => 0.165],
        // Azure GPT-6 Luna, Data Zone Standard EU, USD / milion tokenů (ověřeno 4. 11. 2026).
        // https://azure.microsoft.com/en-us/blog/gpt-6-astra-sol-and-luna-for-production-agents-in-microsoft-foundry/
        // https://developers.openai.com/api/docs/models/gpt-6-luna (dlouhý vstup nad 272 000 tokenů).
        // Azure uvádí jedinou sazbu za cache write bez rozlišení životnosti.
        'gpt-6-luna' => ['input' => 0.12, 'output' => 0.60, 'cache_read' => 0.012, 'cache_write_short' => 0.15, 'cache_write_long' => 0.15,
            'long_prompt' => ['above_tokens' => 272_000, 'prices' => ['input' => 0.24, 'output' => 0.90, 'cache_read' => 0.024, 'cache_write_short' => 0.30, 'cache_write_long' => 0.30]]],
    ],

    // Cenou tohoto modelu se do útraty firmy započte volání modelu mimo ceník (návrh §1.6).
    'unpriced_estimate_model' => 'claude-sonnet-5-5',

    // Syntéza řeči (#2446) má vlastní ceník: účtuje zvukové tokeny, cena textového modelu by ji podhodnotila.
    'speech' => [
        // USD za milion vstupních textových a výstupních zvukových tokenů, sazby platné od 1. 1. 2027.
        // https://cloud.google.com/text-to-speech/pricing (Gemini 3.8 TTS, ověřeno 26. 12. 2026).
        'prices' => [
            'gemini-3.8-flash-lite-tts' => ['input' => 1.0, 'output' => 12.0, 'cache_read' => 0, 'cache_write_short' => 0, 'cache_write_long' => 0],
            'gemini-3.8-flash-tts' => ['input' => 1.0, 'output' => 18.0, 'cache_read' => 0, 'cache_write_short' => 0, 'cache_write_long' => 0],
        ],
        // Cenou tohoto hlasu, nejdražšího v ceníku, se započte řeč modelu mimo ceník.
        'unpriced_estimate_model' => 'gemini-3.8-flash-tts',
    ],

    'evals' => [
        'cases' => base_path('evals/cases'),
        'reports' => storage_path('app/evals'),
        // Jediná databáze, nad kterou `evals:run` smí běžet (firmy běhů v ní zůstávají).
        'database' => env('EVALS_DATABASE', 'remeslobot_evals'),
        // Varianty modelu věty, které pouští případ `kind: change_sentence` s `compare: true`.
        // Výběr variant pro běh (`EVAL_SENTENCE_VARIANTS`, jména oddělená čárkou); prázdné = všechny.
        'change_sentence_only' => array_values(array_filter(explode(',', (string) env('EVAL_SENTENCE_VARIANTS', '')))),
        'change_sentence_variants' => [
            ['name' => 'haiku-off-low', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
            ['name' => 'haiku-adaptive-low', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
            ['name' => 'haiku-adaptive-medium', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'medium'],
            ['name' => 'haiku-adaptive-high', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'high'],
            ['name' => 'sonnet-minimal-low', 'model' => 'claude-sonnet-5-5', 'thinking' => 'minimal', 'effort' => 'low'],
            ['name' => 'sonnet-adaptive-low', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
            ['name' => 'sonnet-adaptive-medium', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'medium'],
            ['name' => 'sonnet-adaptive-high', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'high'],
        ],
    ],

];
