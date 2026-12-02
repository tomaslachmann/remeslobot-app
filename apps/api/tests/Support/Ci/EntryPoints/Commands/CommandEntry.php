<?php

namespace Tests\Support\Ci\EntryPoints\Commands;

use Tests\Support\Ci\EntryPoints\EntryPoint;

/** Příkaz konzole: test ho volá jménem z `$signature` (`artisan('evals:run --suite=x')`). */
final readonly class CommandEntry implements EntryPoint
{
    /** Jméno příkazu na začátku řetězce (`evals:run {--suite=}`): strukturovaný identifikátor, ne jazyk. */
    private const string NAME = '/^([a-z][\w-]*:[\w:-]+)(?:\s|$)/';

    public function keys(string $path, array $declared, array $strings): array
    {
        return str_ends_with($path, 'Command.php') ? array_values(array_unique(array_merge(...array_map($this->called(...), $strings)))) : [];
    }

    public function called(string $literal): array
    {
        return preg_match(self::NAME, $literal, $match) === 1 ? [$match[1]] : [];
    }
}
