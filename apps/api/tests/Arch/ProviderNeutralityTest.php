<?php

/*
 * Port modelu je neutrální vůči poskytovateli (ADR 0041): tvar API skládají a čtou jen překladače
 * ve svých adresářích formátu, ne transport, doména, konfigurace ani zbytek aplikace.
 */

const PROVIDER_KEYS = [
    'tool_use', 'tool_use_id', 'input_schema', 'cache_control', 'output_config',
    'disable_parallel_tool_use', 'input_json_delta', 'tool_calls', 'function_call',
    'between_tools', 'json_schema', 'parallel_tool_calls', 'prompt_cache_key', 'max_output_tokens',
    'ephemeral', 'prompt_cache_retention',
];

/** Adresáře formátu API vůči `app/`. Od #110 přibude `Domain/Ai/Internal/ChatCompletions`. */
const FORMAT_DIRECTORIES = [
    'Domain/Ai/Internal/AnthropicMessages/',
    'Domain/Ai/Internal/OpenAiResponses/',
];

/**
 * PHP soubory pod adresářem `apps/api/{$dir}` včetně podadresářů: cesta vůči `apps/api` => obsah.
 *
 * @return array<string, string>
 */
function phpFilesUnder(string $dir): array
{
    $root = (string) realpath(__DIR__.'/../..');
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[substr((string) $file->getRealPath(), strlen($root) + 1)] = (string) file_get_contents($file->getRealPath());
        }
    }

    ksort($files);

    return $files;
}

function providerKeysPattern(): string
{
    return '/\b('.implode('|', PROVIDER_KEYS).')\b/';
}

test('klíče API poskytovatele jsou jen v adresářích formátu', function () {
    $files = [...phpFilesUnder('app'), ...phpFilesUnder('config')];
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

test('test klíčů poskytovatele hlídá skutečné adresáře, kde klíče jsou', function () {
    foreach (FORMAT_DIRECTORIES as $dir) {
        expect(implode('', phpFilesUnder("app/{$dir}")))->toMatch(providerKeysPattern());
    }
});

arch('doménové typy portu nemají vlastní serializaci do tvaru API')
    ->expect('App\Domain\Ai')
    ->classes()
    ->not->toImplement(JsonSerializable::class)
    ->ignoring('App\Domain\Ai\Internal');

test('doménové typy portu nemají toArray', function () {
    $classes = [];

    foreach (array_keys(phpFilesUnder('app/Domain/Ai')) as $path) {
        if (! str_starts_with($path, 'app/Domain/Ai/Internal/')) {
            $classes[] = 'App\\'.str_replace('/', '\\', substr($path, strlen('app/'), -strlen('.php')));
        }
    }

    expect($classes)->toContain('App\Domain\Ai\Calls\RecordedCall', 'App\Domain\Ai\Canonical\Codec', 'App\Domain\Ai\Stream\Failed')
        ->and(array_values(array_filter($classes, fn (string $class) => method_exists($class, 'toArray'))))->toBe([]);
});

test('doména nezná TTL ani breakpointy cache, jen stabilní prefix', function () {
    $names = [];

    foreach (array_keys(phpFilesUnder('app/Domain/Ai')) as $path) {
        if (! str_starts_with($path, 'app/Domain/Ai/Internal/')) {
            $class = new ReflectionClass('App\\'.str_replace('/', '\\', substr($path, strlen('app/'), -strlen('.php'))));
            // Vlastnosti, konstanty (i případy enumů) a metody.
            array_push(
                $names,
                ...array_map(fn (ReflectionProperty $property) => $property->getName(), $class->getProperties()),
                ...array_keys($class->getConstants()),
                ...array_map(fn (ReflectionMethod $method) => $method->getName(), $class->getMethods()),
            );
        }
    }

    expect($names)->toContain('stablePrefix', 'MAX_STRICT_TOOLS', 'Adaptive', 'withEffort')
        ->and(preg_grep('/\\bttl\\b|(?<![a-z])ttl(?![a-z])|Ttl|TTL|breakpoint|Breakpoint|BREAKPOINT|cache_?control|CacheControl|CACHE_CONTROL|ephemeral|Ephemeral|EPHEMERAL/', $names))->toBe([]);
});
