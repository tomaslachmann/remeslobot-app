<?php

namespace App\Domain\Assistant\Context\Dossier\Observations;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Support\Registry\Named;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Zdroj postřehů ve složce (CONTEXT: Postřeh; ADR 0044, smyčka učení #1207): ve stejném tvaru jako
 * {@see OpenItemSource} vrátí pro ohnisko složky řádky za období, každý s adresou záznamu, o který se opírá.
 * Řádek říká, co se stalo, ne co z toho plyne; kód nic nepočítá na „vzor“ a nečte text (ADR 0041), opakování
 * pozná model. Text od zákazníka je jen v obalu se zdrojem.
 *
 * Modul v podsložce `Observations/<Zdroj>` registrovaný ve `WatcherServiceProvider` pod `OBSERVATIONS`; jeho jméno
 * je jméno části. Složka se podle zdroje nevětví: nový zdroj (doklady, peníze, výloha…) = nový modul a registrace.
 *
 * @phpstan-import-type Focus from DossierSubject
 *
 * @phpstan-type Observation array{at: string, address: string}&array<string, mixed>
 */
interface ObservationSource extends Named
{
    /** Druh adresy karty (návrhu řemeslníkovi) v řádku postřehu: `proposals/<uuid>`. */
    public const string CARD = 'proposals';

    /**
     * Postřehy subjektu od `$since`, nejvýš `$limit` nejnovějších, od nejstaršího, ve firmě z `CompanyContext::run()`
     * volajícího. `at` je čas v pásmu firmy, `address` adresa záznamu (`druh/uuid`). Prázdné, když se zdroj
     * subjektu netýká.
     *
     * @param  Focus  $focus
     * @return list<Observation>
     */
    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array;
}
