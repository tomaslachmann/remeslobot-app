<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Rejection;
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
 * Částku záznamu druh nepočítá sám: bere ji ze součtů dokladu ({@see DocumentTotals}) nebo ze
 * stavu jeho úhrady (ADR 0039). Sečte je registr
 * ({@see RecordKinds::total()}), který druhu podá jen záznamy za pevnou hranicí; druh je zúží
 * o filtry dotazu stejně jako při výpisu, ale načte všechny, které odpovídají: strop řádků výpisu
 * ({@see RecordQuery::page()}, {@see RecordQuery::top()}) by součet tiše ořízl.
 *
 * Míra, jejíž záznamy jsou v různých měnách (náklady, #1543), sčítá vždy jen jednu: kterou, řekne `$currencyOf`
 * z dotazu, jinak platí pevná `$currency`. Co do součtu nevstoupilo (jiná měna, nejasná částka), řeknou
 * poznámky `$notes`, aby se z čísla nedalo usoudit, že je úplné.
 */
final readonly class Measure
{
    public const string CZK = 'CZK';

    /**
     * @param  Closure(Builder<Model>, RecordQuery): iterable<int>  $amounts  částky záznamů z `$records` (už s pevnou hranicí), které odpovídají filtrům dotazu, v haléřích
     * @param  string  $currency  měna částek (ISO 4217)
     * @param  (Closure(RecordQuery): string)|null  $currencyOf  měna součtu podle dotazu; `null` = vždy `$currency`
     * @param  (Closure(Builder<Model>, RecordQuery): list<string>)|null  $notes  věty pro model o tom, co do součtu dotazu nevstoupilo
     */
    public function __construct(
        public string $name,
        public string $description,
        private Closure $amounts,
        public string $currency = self::CZK,
        private ?Closure $currencyOf = null,
        private ?Closure $notes = null,
    ) {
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

    /** Měna součtu pro dotaz (ISO 4217). Volá jen {@see RecordKinds::total()}. */
    public function currencyFor(RecordQuery $query): string
    {
        return $this->currencyOf === null ? $this->currency : ($this->currencyOf)($query);
    }

    /**
     * Co do součtu dotazu nevstoupilo, věty pro model; prázdné, když je součet úplný. Volá jen {@see RecordKinds::total()}.
     *
     * @param  Builder<Model>  $records  záznamy druhu už s pevnou hranicí
     * @return list<string>
     */
    public function notes(Builder $records, RecordQuery $query): array
    {
        return $this->notes === null ? [] : ($this->notes)($records, $query);
    }

    /**
     * Míra druhu podle jména ze vstupu.
     *
     * @param  RecordKind<Model>  $kind
     *
     * @throws Rejection druh se nesčítá, nebo tuhle míru nemá; text říká, které má
     */
    public static function named(RecordKind $kind, string $name): self
    {
        $names = [];

        foreach ($kind->measures() as $measure) {
            if ($measure->name === $name) {
                return $measure;
            }
            $names[] = $measure->name;
        }

        throw new Rejection(
            'unknown_measure',
            $names === []
                ? "Druh záznamu {$kind->name()} se nesčítá, nic se nespočítalo."
                : "Druh záznamu {$kind->name()} součet {$name} nemá, nic se nespočítalo. Sčítat jde: ".implode(', ', $names).'.',
            ['kind' => $kind->name(), 'measures' => $names],
        );
    }
}
