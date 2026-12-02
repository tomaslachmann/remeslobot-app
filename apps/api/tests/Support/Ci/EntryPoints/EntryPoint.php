<?php

namespace Tests\Support\Ci\EntryPoints;

/**
 * Druh vstupního bodu, který test volá textem, ne importem ({@see EntryPoints}): vstupní bod má klíče (segment adresy,
 * jméno příkazu) a řetězec testu nese klíče, které volá.
 */
interface EntryPoint
{
    /**
     * Klíče, kterými se `$path` volá; prázdné, když `$path` tímto druhem vstupního bodu není.
     *
     * @param  list<string>  $declared  krátká jména tříd, které `$path` deklaruje
     * @param  list<string>  $strings  řetězcové literály `$path`
     * @return list<string>
     */
    public function keys(string $path, array $declared, array $strings): array;

    /**
     * Klíče, které volá řetězcový literál testu.
     *
     * @return list<string>
     */
    public function called(string $literal): array;
}
