<?php

/*
 * Port modelu je neutrální vůči poskytovateli (ADR 0041): tvar API skládají a čtou jen překladače
 * ve svých adresářích formátu, ne transport, doména ani zbytek aplikace.
 */

const PROVIDER_KEYS = [
    'tool_use', 'tool_use_id', 'input_schema', 'cache_control', 'output_config',
    'disable_parallel_tool_use', 'input_json_delta', 'tool_calls', 'function_call',
];

/** Adresáře formátu API vůči `app/`. Od #110 přibude `Domain/Ai/Internal/ChatCompletions`. */
const FORMAT_DIRECTORIES = [
    'Domain/Ai/Internal/AnthropicMessages/',
    'Domain/Ai/Internal/OpenAiResponses/',
];

test('klíče API poskytovatele jsou jen v adresářích formátu', function () {
    $app = (string) realpath(__DIR__.'/../../app');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));
    $pattern = '/\b('.implode('|', PROVIDER_KEYS).')\b/';
    $violations = [];

    foreach ($files as $file) {
        $path = substr((string) $file->getRealPath(), strlen($app) + 1);

        if ($file->getExtension() !== 'php' || array_filter(FORMAT_DIRECTORIES, fn (string $dir) => str_starts_with($path, $dir)) !== []) {
            continue;
        }

        if (preg_match_all($pattern, (string) file_get_contents($file->getRealPath()), $found) > 0) {
            $violations[$path] = array_values(array_unique($found[1]));
        }
    }

    expect($violations)->toBe([]);
});

test('test klíčů poskytovatele hlídá skutečné adresáře, kde klíče jsou', function () {
    foreach (FORMAT_DIRECTORIES as $dir) {
        $code = implode('', array_map('file_get_contents', glob(__DIR__.'/../../app/'.$dir.'*.php') ?: []));

        expect($code)->toMatch('/\b('.implode('|', PROVIDER_KEYS).')\b/');
    }
});

arch('doménové typy portu nemají vlastní serializaci do tvaru API')
    ->expect('App\Domain\Ai')
    ->classes()
    ->not->toImplement(JsonSerializable::class)
    ->ignoring('App\Domain\Ai\Internal');

test('doménové typy portu nemají toArray', function () {
    $classes = array_map(
        fn (string $file) => 'App\\Domain\\Ai\\'.basename($file, '.php'),
        glob(__DIR__.'/../../app/Domain/Ai/*.php') ?: [],
    );

    expect(array_values(array_filter($classes, fn (string $class) => method_exists($class, 'toArray'))))->toBe([]);
});
