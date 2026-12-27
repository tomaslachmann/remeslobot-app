<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\People\Person;

/**
 * Lidé úkonu ({@see Act}) pro druh, který se ptá na každého z nich: nejdřív další dotčení v pořadí úkonu (příjemce je
 * první, takže dohoda pro celou firmu patří jemu), nakonec zákazník, i když úkon člověka nemá (`null`: platí jen dohody
 * firmy a zakázky). Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final class ActPeople
{
    /** @return list<Person|null> */
    public static function of(Act $act): array
    {
        $ids = [...$act->others, ...($act->customerId === null ? [] : [$act->customerId])];
        $people = $ids === [] ? [] : Person::query()->with('roles')->whereIn('id', $ids)->get()->keyBy('id')->all();

        return [
            ...array_values(array_filter(array_map(fn (string $id): ?Person => $people[strtolower($id)] ?? null, $act->others))),
            $act->customerId === null ? null : ($people[strtolower($act->customerId)] ?? null),
        ];
    }
}
