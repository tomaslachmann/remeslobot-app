<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Documents\Totals\DocumentTotals;
use App\Support\Registry\Named;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Míra druhu záznamu (CONTEXT: Míra, #842, #922): co smí druh sčítat. Nese stálé jméno, popis pro
 * model a výpočet: částky záznamů, které odpovídají dotazu, v haléřích.
 *
 * Míra je vždy v penězích. Částku záznamu druh nepočítá sám: bere ji ze součtů dokladu
 * ({@see DocumentTotals}) nebo ze stavu jeho úhrady (ADR 0039). Sečte je registr
 * ({@see RecordKinds::total()}), který druhu podá jen záznamy za pevnou hranicí; druh je zúží
 * o filtry dotazu stejně jako při výpisu, ale načte všechny, které odpovídají: strop řádků výpisu
 * ({@see RecordQuery::page()}, {@see RecordQuery::top()}) by součet tiše ořízl.
 */
final readonly class Measure
{
    public const string CZK = 'CZK';

    /**
     * @param  Closure(Builder<Model>, RecordQuery): iterable<int>  $amounts  částky záznamů z `$records` (už s pevnou hranicí), které odpovídají filtrům dotazu, v haléřích
     * @param  string  $currency  měna částek (ISO 4217)
     */
    public function __construct(public string $name, public string $description, private Closure $amounts, public string $currency = self::CZK)
    {
        if (preg_match('/'.Named::PATTERN.'/', $name) !== 1) {
            throw new InvalidArgumentException("Součet má jméno „{$name}“ mimo tvar ".Named::PATTERN.'.');
        }
    }

    /**
     * Částky záznamů, které odpovídají dotazu, každý záznam jednou. Volá jen {@see RecordKinds::total()}.
     *
     * @param  Builder<Model>  $records  záznamy druhu už s pevnou hranicí
     * @return list<int>
     */
    public function amounts(Builder $records, RecordQuery $query): array
    {
        $amounts = [];
        foreach (($this->amounts)($records, $query) as $amount) {
            $amounts[] = $amount;
        }

        return $amounts;
    }
}
