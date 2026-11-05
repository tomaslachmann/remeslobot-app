<?php

namespace App\Support\Registry;

use Illuminate\Contracts\Foundation\Application;
use LogicException;
use ReflectionClass;
use Throwable;

/**
 * Kanonický registr variant podle jména (druhy návrhů, navazující kroky, odložené příkazy…):
 * nový registr variant ho dědí. Sestaví se z modulů registrovaných pod tagem ({@see bind()});
 * dvě varianty se stejným jménem jsou chyba ({@see UniqueNames}), jméno mimo tvar
 * {@see namePattern()} (výchozí {@see Named::PATTERN}) také. Jádro modulu variantu jen
 * najde podle uloženého jména, nevětví se.
 *
 * @template T of Named
 */
abstract class NamedRegistry
{
    /** @var array<string, T> */
    private array $items;

    /**
     * Potomek s vlastním konstruktorem musí zavolat parent::__construct($items) a registruje
     * se vlastní továrnou ({@see bind()} ho odmítne).
     *
     * @param  iterable<mixed>  $items  moduly pod tagem registru; jiná třída pod tagem je chyba registrace
     */
    public function __construct(iterable $items)
    {
        $type = $this->type();
        $typed = [];

        foreach ($items as $item) {
            $typed[] = $item instanceof $type ? $item : throw new LogicException(sprintf('%s %s neimplementuje %s.', $this->kind(), get_debug_type($item), $type));

            if (preg_match('/'.$this->namePattern().'/', $item->name()) !== 1) {
                throw new LogicException(sprintf('%s %s má jméno „%s“ mimo tvar %s.', $this->kind(), get_debug_type($item), $item->name(), $this->namePattern()));
            }
        }

        $this->items = UniqueNames::index($typed, fn (Named $item) => $item->name(), $this->kind());
    }

    /**
     * Zaregistruje registr jako singleton z modulů pod tagem. Registr s vlastním konstruktorem
     * (další závislosti) odmítne hned při registraci, ne až při prvním získání: ten se
     * registruje vlastní továrnou.
     */
    public static function bind(Application $app, string $tag): void
    {
        $class = new ReflectionClass(static::class);
        $declaring = $class->getConstructor()?->getDeclaringClass()->getName();

        if ($declaring !== self::class) {
            throw new LogicException(static::class.' má vlastní konstruktor, registruj ho vlastní továrnou.');
        }

        $app->singleton(static::class, fn (Application $app) => $class->newInstance($app->tagged($tag)));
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
     * Tvar jména varianty. Jiný tvar než {@see Named::PATTERN} má jen registr, jehož jména
     * předepisuje rozhodnutí; sdílený tvar nerozšiřovat, je z něj CHECK sloupců v migracích.
     */
    protected function namePattern(): string
    {
        return Named::PATTERN;
    }

    /**
     * @return T|null
     */
    public function find(string $name): ?Named
    {
        return $this->items[$name] ?? null;
    }

    /**
     * Varianta podle jména. Výchozí {@see missing()} hází `LogicException` (jméno už je
     * v datech, chybějící modul je chyba nasazení); registr, jehož jméno přichází ze vstupu,
     * vrátí z {@see missing()} doménovou výjimku.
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
