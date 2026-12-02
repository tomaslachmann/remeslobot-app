<?php

namespace Tests\Support\Ci\EntryPoints;

use Tests\Support\Ci\EntryPoints\Commands\CommandEntry;
use Tests\Support\Ci\EntryPoints\Controllers\ControllerEntry;
use Tests\Support\Ci\EntryPoints\Middleware\MiddlewareEntry;
use Tests\Support\Ci\RouteUsage;

/**
 * Vstupní body, které test volá textem, ne importem (#834, review #1724): kontroler a middleware adresou z rout,
 * příkaz konzole jménem. Volajícím je soubor testů, který text nese, i pomůcka v `tests/Support`; její uživatele dá graf.
 */
final readonly class EntryPoints
{
    /**
     * @param  array<string, list<string>>  $declared  soubor => krátká jména tříd, které deklaruje
     * @param  array<string, list<string>>  $strings  soubor => řetězcové literály
     * @return array<string, list<string>> vstupní bod => soubory testů, které ho volají
     */
    public static function callers(array $declared, array $strings, RouteUsage $routes): array
    {
        $callers = [];
        foreach ([new ControllerEntry($routes), new MiddlewareEntry($routes), new CommandEntry] as $kind) {
            $index = self::index($kind, $strings);
            foreach ($declared as $path => $names) {
                $tests = [];
                foreach ($kind->keys($path, $names, $strings[$path]) as $key) {
                    array_push($tests, ...$index[$key] ?? []);
                }
                if ($tests !== []) {
                    $callers[$path] = array_values(array_unique([...$callers[$path] ?? [], ...$tests]));
                }
            }
        }

        return $callers;
    }

    /**
     * @param  array<string, list<string>>  $strings
     * @return array<string, list<string>> klíč => soubory testů, jejichž řetězec ho volá
     */
    private static function index(EntryPoint $kind, array $strings): array
    {
        $index = [];
        foreach ($strings as $path => $literals) {
            if (! str_starts_with($path, 'tests/')) {
                continue;
            }
            $keys = [];
            foreach ($literals as $literal) {
                array_push($keys, ...$kind->called($literal));
            }
            foreach (array_unique($keys) as $key) {
                $index[$key][] = $path;
            }
        }

        return $index;
    }
}
