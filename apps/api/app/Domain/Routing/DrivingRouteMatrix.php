<?php

namespace App\Domain\Routing;

use App\Domain\Location\GeoPoint;
use Closure;
use OutOfBoundsException;

/**
 * Dojezdy z několika poloh do několika poloh najednou: řádek je výchozí poloha, sloupec cílová,
 * v pořadí, v jakém je volající poslal. Každá dvojice má vlastní stav; neznámý dojezd jedné
 * dvojice nic neříká o ostatních.
 */
final readonly class DrivingRouteMatrix
{
    /** @param  list<list<DrivingRoute>>  $rows */
    public function __construct(private array $rows) {}

    /** Všechny dvojice se stejným výsledkem (výpadek služby). */
    public static function filled(int $fromCount, int $toCount, DrivingRoute $route): self
    {
        return new self(array_fill(0, $fromCount, array_fill(0, $toCount, $route)));
    }

    /**
     * Spočítá dojezdy jen mezi polohami v pokrytí; dvojice s polohou mimo něj je
     * {@see DrivingRoute::outsideCoverage()} a k výpočtu nejde.
     *
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     * @param  list<bool>  $fromCovered  stejně dlouhé jako `$from`
     * @param  list<bool>  $toCovered  stejně dlouhé jako `$to`
     * @param  Closure(list<GeoPoint>, list<GeoPoint>): self  $compute
     */
    public static function amongCovered(array $from, array $to, array $fromCovered, array $toCovered, Closure $compute): self
    {
        $keptFrom = array_keys(array_filter($fromCovered));
        $keptTo = array_keys(array_filter($toCovered));
        $inner = $keptFrom === [] || $keptTo === []
            ? null
            : $compute(array_map(fn (int $index) => $from[$index], $keptFrom), array_map(fn (int $index) => $to[$index], $keptTo));
        $rowOf = array_flip($keptFrom);
        $columnOf = array_flip($keptTo);

        $rows = [];
        foreach (array_keys($from) as $row) {
            $routes = [];
            foreach (array_keys($to) as $column) {
                $routes[] = $inner !== null && isset($rowOf[$row], $columnOf[$column])
                    ? $inner->between($rowOf[$row], $columnOf[$column])
                    : DrivingRoute::outsideCoverage();
            }
            $rows[] = $routes;
        }

        return new self($rows);
    }

    /** Dojezd z `$from`-té výchozí polohy do `$to`-té cílové (od nuly). */
    public function between(int $from, int $to): DrivingRoute
    {
        return $this->rows[$from][$to] ?? throw new OutOfBoundsException("Matice dojezdů nemá dvojici {$from}, {$to}.");
    }
}
