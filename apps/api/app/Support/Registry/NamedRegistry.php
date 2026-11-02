<?php

namespace App\Support\Registry;

use LogicException;

/**
 * Registr variant podle jména (druhy návrhů, navazující kroky, odložené příkazy…). Sestaví
 * se z modulů registrovaných pod tagem; dvě varianty se stejným jménem jsou chyba
 * ({@see UniqueNames}). Jádro modulu variantu jen najde podle uloženého jména, nevětví se.
 *
 * @template T of Named
 */
abstract class NamedRegistry
{
    /** @var array<string, T> */
    private array $items;

    /**
     * @param  iterable<mixed>  $items  moduly pod tagem registru; jiná třída pod tagem je chyba registrace
     */
    public function __construct(iterable $items)
    {
        $type = $this->type();
        $typed = [];

        foreach ($items as $item) {
            $typed[] = $item instanceof $type ? $item : throw new LogicException(sprintf('%s %s neimplementuje %s.', $this->kind(), get_debug_type($item), $type));
        }

        $this->items = UniqueNames::index($typed, fn (Named $item) => $item->name(), $this->kind());
    }

    /** Co se registruje, do chybové zprávy („Druh návrhu“). */
    abstract protected function kind(): string;

    /**
     * Rozhraní modulů registru.
     *
     * @return class-string<T>
     */
    abstract protected function type(): string;

    /**
     * @return T|null
     */
    public function find(string $name): ?Named
    {
        return $this->items[$name] ?? null;
    }

    /**
     * Varianta, jejíž jméno už je v datech: chybějící je chyba nasazení, ne vstupu.
     *
     * @return T
     */
    public function get(string $name): Named
    {
        return $this->items[$name] ?? throw new LogicException("{$this->kind()} {$name} není registrovaný.");
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->items);
    }
}
