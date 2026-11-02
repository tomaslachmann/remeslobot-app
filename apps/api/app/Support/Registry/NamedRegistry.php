<?php

namespace App\Support\Registry;

use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Throwable;

/**
 * Kanonický registr variant podle jména (druhy návrhů, navazující kroky, odložené příkazy…):
 * nový registr variant ho dědí. Sestaví se z modulů registrovaných pod tagem ({@see bind()});
 * dvě varianty se stejným jménem jsou chyba ({@see UniqueNames}), jméno mimo tvar
 * {@see Named::PATTERN} také. Jádro modulu variantu jen
 * najde podle uloženého jména, nevětví se.
 *
 * @template T of Named
 */
abstract class NamedRegistry
{
    /** @var array<string, T> */
    private array $items;

    /**
     * Potomek s vlastním konstruktorem musí zavolat parent::__construct($items).
     *
     * @param  iterable<mixed>  $items  moduly pod tagem registru; jiná třída pod tagem je chyba registrace
     */
    public function __construct(iterable $items)
    {
        $type = $this->type();
        $typed = [];

        foreach ($items as $item) {
            $typed[] = $item instanceof $type ? $item : throw new LogicException(sprintf('%s %s neimplementuje %s.', $this->kind(), get_debug_type($item), $type));

            if (preg_match('/'.Named::PATTERN.'/', $item->name()) !== 1) {
                throw new LogicException(sprintf('%s %s má jméno „%s“ mimo tvar %s.', $this->kind(), get_debug_type($item), $item->name(), Named::PATTERN));
            }
        }

        $this->items = UniqueNames::index($typed, fn (Named $item) => $item->name(), $this->kind());
    }

    /** Registry s dalšími závislostmi v konstruktoru se registrují vlastní továrnou. */
    public static function bind(Application $app, string $tag): void
    {
        // @phpstan-ignore new.static (Registry s dalšími závislostmi používají vlastní továrnu.)
        $app->singleton(static::class, fn (Application $app) => new static($app->tagged($tag)));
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
        return $this->items[$name] ?? throw $this->missing($name);
    }

    /** Výjimka pro neregistrované jméno; doména ji může upřesnit. */
    protected function missing(string $name): Throwable
    {
        return new LogicException("{$this->kind()} {$name} není registrovaný.");
    }

    /**
     * @return list<T>
     */
    public function all(): array
    {
        return array_values($this->items);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->items);
    }
}
