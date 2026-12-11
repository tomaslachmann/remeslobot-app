<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Agreements\Agreements;
use App\Http\Controllers\Controller;
use App\Http\Resources\Drawer\DrawerAgreementsResource;
use App\Http\Resources\Proposals\ProposalCards;
use App\Support\Tenancy\UserContext;

/** Přihrádka Dohody (#295): na čem se řemeslník s parťákem domluvil, jen ke čtení. */
final class DrawerAgreementsController extends Controller
{
    /**
     * Dohody v pěti oddílech v pevném pořadí.
     *
     * Číst je mohou všichni aktivní členové firmy.
     *
     * `autonomy` je, co smí Bára sama podle dohod firmy o samostatnosti: oblast, úroveň (`ask`, `do_and_tell`, `alone`) a `allows`, jestli dohoda dnes něco povolí (oblast, ve které zatím žádný úkon samostatnost nemá, nepovolí nic); oblast bez dohody je v přehledu s úrovní `ask` a Bára se v ní zeptá.
     * `rules` jsou dohody, které teď platí, od nejnovější: věta, původ, rozsah a jestli je vynucuje kód
     * (`enforced`), nebo je to věta, kterou se Bára řídí. `learned` je první stránka toho, co se Bára naučila
     * a čtenář to smí vidět, od nejnovějšího, ve stejném tvaru jako výpis záznamů druhu `memories`; další stránky
     * čte ten výpis s `next_cursor`. Zapomenout jde každou položku zvlášť. `waiting` jsou návrhy dohod, které
     * čekají na „ano“, ve tvaru čekajícího návrhu, od nejstaršího; klíč chybí, když nic nečeká, a oddíl se pak
     * nekreslí. `fixed_boundaries` jsou pevné hranice, které nejdou vypnout: stálé kódy v pevném pořadí, větu
     * k nim má aplikace; `per_day` je strop zpráv, které Bára zákazníkovi za den zahájí sama,
     * `from` a `until` u `quiet_hours` hodiny noční zdi v čase firmy, kdy sama nezačne nikdy. Okno zpráv firmy, které
     * řemeslník mění, mezi pevnými hranicemi není.
     */
    public function show(Agreements $agreements, ProposalCards $cards, string $company): DrawerAgreementsResource
    {
        $overview = $agreements->overview(Actor::tradesman(strtolower($company), UserContext::active()));

        return new DrawerAgreementsResource($overview, $cards->of($overview->waiting));
    }
}
