<?php

namespace App\Domain\Events;

/**
 * Typ události, který nese typované vazby na agregáty (ADR 0038): sloupce `<agregát>_id`
 * v `domain_events`, podle kterých se log filtruje (časová osa agregátu). Vazbu deklaruje
 * sám typ, log ji jen zapíše; jádro tak nezná jména modulů a nevětví se podle druhu.
 * Vazbu smí nést i událost jiného agregátu (třeba nabídka svou zakázku).
 */
interface LinksAggregates
{
    /**
     * Sloupec vazby => ID agregátu, nebo `null`, když vazba u téhle události není.
     * Sloupec musí v `domain_events` existovat a nesmí přepsat vlastní sloupec logu.
     *
     * @param  array<string, mixed>  $payload  payload ověřený podle schématu
     * @return array<string, string|null>
     */
    public function links(string $aggregateId, array $payload): array;
}
