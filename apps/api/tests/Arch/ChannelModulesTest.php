<?php

use App\Domain\Rooms\Channels\Channel;

/*
 * Kanály zpráv jsou moduly v registru (CLAUDE.md): jádro místností se podle kanálu nevětví,
 * takže jméno kanálu jako hodnota v kódu je jen v podsložce jeho modulu.
 */
test('jádro místností nezná jména kanálů, ty jsou jen v jejich modulech', function () {
    $root = realpath(__DIR__.'/../../app/Domain/Rooms');
    $names = array_map(function (string $module) {
        $class = 'App\\Domain\\Rooms\\Channels\\'.basename(dirname($module)).'\\'.basename($module, '.php');
        $channel = new $class;

        return $channel instanceof Channel ? $channel->name() : throw new LogicException("{$class} není kanál.");
    }, glob($root.'/Channels/*/*.php') ?: []);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator((string) $root, FilesystemIterator::SKIP_DOTS));
    $violations = [];

    foreach ($files as $file) {
        $path = (string) $file->getRealPath();

        if ($file->getExtension() !== 'php' || preg_match('~/Channels/[^/]+/~', $path) === 1) {
            continue;
        }

        $code = (string) file_get_contents($path);

        foreach ($names as $name) {
            if (str_contains($code, "'{$name}'") || str_contains($code, "\"{$name}\"")) {
                $violations[] = substr($path, strlen((string) $root) + 1).": {$name}";
            }
        }
    }

    expect($names)->not->toBe([])->and($violations)->toBe([]);
});
