<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Port modelu je neutrální vůči poskytovateli (ADR 0041): tvar API skládají a čtou jen překladače
 * ve svých adresářích formátu, ne transport, doména, konfigurace ani zbytek aplikace.
 */

const PROVIDER_KEYS = [
    'tool_use', 'tool_use_id', 'input_schema', 'cache_control', 'output_config',
    'disable_parallel_tool_use', 'input_json_delta', 'tool_calls', 'function_call',
    'between_tools', 'json_schema', 'parallel_tool_calls', 'prompt_cache_key', 'max_output_tokens',
    'ephemeral', 'prompt_cache_retention', 'cache_creation',
    'finish_reason', 'tool_choice', 'reasoning_effort', 'response_format', 'prompt_tokens', 'completion_tokens',
];

/** Kde smí být životnosti cache Anthropicu (5m, 1h) mimo jeho překladač, a proč (#754). */
const CACHE_LIFETIME_EXCEPTIONS = [
    'app/Domain/Ai/Internal/Canonical/UsageFields.php' => 'čte uložené odpovědi verze 3 do konce retence model_calls',
];

/** Adresáře formátu API vůči `app/`. Každý podporovaný formát má vlastní adresář. */
const FORMAT_DIRECTORIES = [
    'Domain/Ai/Internal/AnthropicMessages/',
    'Domain/Ai/Internal/OpenAiResponses/',
    'Domain/Ai/Internal/ChatCompletions/',
];

/**
 * Doménové typy portu: třídy modulu AI mimo `Internal`.
 *
 * @return list<string>
 */
function portClasses(): array
{
    return array_values(array_filter(PhpFiles::classesUnder('app/Domain/Ai'), fn (string $class) => ! str_starts_with($class, 'App\\Domain\\Ai\\Internal\\')));
}

function providerKeysPattern(): string
{
    return '/\b('.implode('|', PROVIDER_KEYS).')\b/';
}

test('klíče API poskytovatele jsou jen v adresářích formátu', function () {
    $files = [...PhpFiles::under('app'), ...PhpFiles::under('config')];
    $violations = [];

    foreach ($files as $path => $code) {
        if (array_filter(FORMAT_DIRECTORIES, fn (string $dir) => str_starts_with($path, "app/{$dir}")) !== []) {
            continue;
        }

        if (preg_match_all(providerKeysPattern(), $code, $found) > 0) {
            $violations[$path] = array_values(array_unique($found[1]));
        }
    }

    expect($files)->toHaveKey('app/Domain/Ai/Stream/ToolCallStart.php')
        ->and($files)->toHaveKey('config/ai.php')
        ->and($violations)->toBe([]);
});

/**
 * Životnosti cache Anthropicu jako součást identifikátoru: podtržítko a velké písmeno jsou
 * oddělovač (`cache_write_5m_tokens`, `cacheWrite1hTokens`, `ephemeral_5m_input_tokens`).
 * Holé `5m`/`1h` se hledá jen v modulu AI a jeho konfiguraci; jinde v aplikaci může být TTL
 * zámku nebo text, proto tam jen se zápisem do cache.
 *
 * @return list<string>
 */
function cacheLifetimeFindings(string $path, string $code): array
{
    $patterns = ['/(?i:cache_?write_?)(5m|1h)(?![a-z0-9])/'];
    if (str_starts_with($path, 'app/Domain/Ai/') || $path === 'config/ai.php') {
        $patterns[] = '/(?<![a-zA-Z0-9])(5m|1h)(?![a-z0-9])/';
    }
    $found = [];
    foreach ($patterns as $pattern) {
        preg_match_all($pattern, $code, $matches);
        array_push($found, ...$matches[0]);
    }

    return array_values(array_unique($found));
}

test('životnosti cache Anthropicu jsou jen v jeho překladači a ve výslovných výjimkách', function () {
    $violations = [];

    foreach ([...PhpFiles::under('app'), ...PhpFiles::under('config')] as $path => $code) {
        if (str_starts_with($path, 'app/Domain/Ai/Internal/AnthropicMessages/') || isset(CACHE_LIFETIME_EXCEPTIONS[$path])) {
            continue;
        }
        if (($found = cacheLifetimeFindings($path, $code)) !== []) {
            $violations[$path] = $found;
        }
    }

    expect($violations)->toBe([]);
});

test('vzor životností cache chytá identifikátory a výjimky nejsou prázdné', function () {
    $files = PhpFiles::under('app');

    expect(cacheLifetimeFindings('app/Domain/Ai/X.php', '$u->cacheWrite5mTokens; $r[\'cache_write_1h_tokens\']; \'ephemeral_5m_input_tokens\'; \'1h\''))
        ->toEqualCanonicalizing(['cacheWrite5m', 'cache_write_1h', '5m', '1h'])
        ->and(cacheLifetimeFindings('app/Domain/Drawer/X.php', 'návrh 11h, zámek 5m, $cacheWrite1hTokens'))->toBe(['cacheWrite1h'])
        ->and(cacheLifetimeFindings('app/Domain/Ai/X.php', 'návrh 11h, 15min, 1hour'))->toBe([])
        ->and(implode('', PhpFiles::under('app/Domain/Ai/Internal/AnthropicMessages')))->toMatch('/ephemeral_5m/');
    foreach (array_keys(CACHE_LIFETIME_EXCEPTIONS) as $path) {
        expect(cacheLifetimeFindings($path, $files[$path]))->not->toBe([]);
    }
});

test('test klíčů poskytovatele hlídá skutečné adresáře, kde klíče jsou', function () {
    foreach (FORMAT_DIRECTORIES as $dir) {
        expect(implode('', PhpFiles::under("app/{$dir}")))->toMatch(providerKeysPattern());
    }
});

arch('doménové typy portu nemají vlastní serializaci do tvaru API')
    ->expect('App\Domain\Ai')
    ->classes()
    ->not->toImplement(JsonSerializable::class)
    ->ignoring('App\Domain\Ai\Internal');

test('doménové typy portu nemají toArray', function () {
    $classes = portClasses();

    expect($classes)->toContain('App\Domain\Ai\Calls\RecordedCall', 'App\Domain\Ai\Canonical\Codec', 'App\Domain\Ai\Stream\Failed')
        ->and(array_values(array_filter($classes, fn (string $class) => method_exists($class, 'toArray'))))->toBe([]);
});

test('doména nezná TTL ani breakpointy cache, jen stabilní prefix', function () {
    $names = [];

    foreach (portClasses() as $className) {
        $class = new ReflectionClass($className);
        // Vlastnosti, konstanty (i případy enumů) a metody.
        array_push(
            $names,
            ...array_map(fn (ReflectionProperty $property) => $property->getName(), $class->getProperties()),
            ...array_keys($class->getConstants()),
            ...array_map(fn (ReflectionMethod $method) => $method->getName(), $class->getMethods()),
        );
    }

    expect($names)->toContain('stablePrefix', 'MAX_STRICT_TOOLS', 'Adaptive', 'withEffort')
        ->and(preg_grep('/\\bttl\\b|(?<![a-z])ttl(?![a-z])|Ttl|TTL|breakpoint|Breakpoint|BREAKPOINT|cache_?control|CacheControl|CACHE_CONTROL|ephemeral|Ephemeral|EPHEMERAL/', $names))->toBe([]);
});

/*
 * `ttl` je běžné jméno i mimo port (zámky cache, rate limiter, `onOneServer`), proto se
 * v celé aplikaci nehlídá; doménu hlídá tenhle test nad jejím kódem.
 */
test('kód domény portu neobsahuje slovníky cache poskytovatele', function () {
    $files = array_filter(
        PhpFiles::under('app/Domain/Ai'),
        fn (string $path) => ! str_starts_with($path, 'app/Domain/Ai/Internal/'),
        ARRAY_FILTER_USE_KEY,
    );
    $violations = [];

    foreach ($files as $path => $code) {
        if (preg_match('/\b(ttl|breakpoint|cache_control|ephemeral)\b/i', $code, $found) === 1) {
            $violations[$path] = $found[0];
        }
    }

    expect($files)->toHaveKey('app/Domain/Ai/Prompt.php')
        ->and($violations)->toBe([]);
});

test('hlavičky providera jsou jen v příslušném překladači a ověření', function () {
    $files = [...PhpFiles::under('app'), ...PhpFiles::under('config')];
    $allowed = [
        'anthropic-version' => 'app/Domain/Ai/Internal/AnthropicMessages/',
        'x-api-key' => 'app/Domain/Ai/Internal/Transport/Anthropic/',
        'api-key' => 'app/Domain/Ai/Internal/Transport/Azure/',
    ];
    $violations = [];
    foreach ($files as $path => $code) {
        foreach ($allowed as $header => $directory) {
            if (preg_match('/(?<![a-z0-9-])'.preg_quote($header, '/').'(?![a-z0-9-])/i', $code) === 1 && ! str_starts_with($path, $directory)) {
                $violations[$path][] = $header;
            }
        }
    }
    expect($violations)->toBe([])
        ->and($files['app/Domain/Ai/Internal/AnthropicMessages/AnthropicTranslator.php'])->toContain('anthropic-version')
        ->and($files['app/Domain/Ai/Internal/Transport/Anthropic/ApiKey.php'])->toContain('x-api-key')
        ->and($files['app/Domain/Ai/Internal/Transport/Azure/ApiKey.php'])->toContain('api-key');
});
