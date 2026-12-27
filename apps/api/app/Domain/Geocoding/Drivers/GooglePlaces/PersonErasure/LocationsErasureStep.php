<?php

namespace App\Domain\Geocoding\Drivers\GooglePlaces\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\People\Erasure\ErasesLateWrites;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro paměť poloh z Google Places (#1569, ADR 0040): poloha domu je osobní údaj, ale vazbu na člověka
 * nemá, proto výmaz kohokoli smaže paměť poloh celé firmy. Jde kdykoli znovu získat, stojí to jen nové dotazy.
 *
 * Aplikace na tabulce mazat nesmí, maže retenční role jiným spojením ({@see EraseCachedLocations}). Uvnitř transakce
 * výmazu by smazání platilo, i když se výmaz vrátí, proto krok jen zařadí job. Řádek fronty se zapíše v téže transakci
 * (fronta `database` je na stejném spojení): po vráceném výmazu job není a po potvrzeném nechybí.
 *
 * Tah, který při výmazu běžel, mohl adresu vymazaného dohledat ještě po něm, proto se paměť maže i při dočištění.
 */
final readonly class LocationsErasureStep implements ErasesLateWrites, ErasureStep
{
    public function name(): string
    {
        return 'geocoded_locations';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        dispatch(new EraseCachedLocations($context->companyId()));
    }

    public function eraseLate(ActionContext $context, array $personIds, InvocationPeriod $started): void
    {
        dispatch(new EraseCachedLocations($context->companyId()));
    }
}
