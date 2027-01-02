<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Sections\Agreements\Agreements;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Book\EndQuestion;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Resources\Drawer\DrawerAgreementsResource;
use App\Http\Resources\Drawer\DrawerRuleEndingResource;
use App\Http\Resources\Proposals\ProposalCards;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Přihrádka Dohody (#295): na čem se řemeslník s parťákem domluvil, a vypínač dohody (#2538). */
final class DrawerAgreementsController extends Controller
{
    /**
     * Dohody v pěti oddílech v pevném pořadí.
     *
     * Číst je mohou všichni aktivní členové firmy.
     *
     * `autonomy` je, co smí Bára sama podle dohod firmy o samostatnosti: oblast, úroveň (`ask`, `act`) a `allows`, jestli dohoda dnes něco povolí (oblast, ve které zatím žádný úkon samostatnost nemá, nepovolí nic); oblast bez dohody je v přehledu s úrovní `ask` a Bára se v ní zeptá.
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

    /**
     * Otázka před vypnutím dohody.
     *
     * Stejná věta, jakou se Bára ptá v rozhovoru: která dohoda skončí, pro koho platí a co bude platit potom. Nic nemění.
     * Dohoda, která mezitím skončila nebo ji nahradila jiná, i dohoda jiné firmy je odmítnutí `rule_not_in_force`.
     *
     * @throws Rejection
     */
    public function ending(EndQuestion $question, string $company, string $version): DrawerRuleEndingResource
    {
        return new DrawerRuleEndingResource($question->text($question->entry($version)));
    }

    /**
     * Vypne dohodu.
     *
     * `version` je `rule_version_id` z přihrádky. Dohoda přestane platit, jako by řemeslník její ukončení potvrdil v rozhovoru;
     * záporná dohoda se místo ní nezapisuje. Vypnout ji může každý aktivní člen firmy. Už ukončená dohoda je odmítnutí `rule_already_ended`, mezitím
     * změněná `rule_version_not_current`, dohoda jiné firmy 404.
     *
     * @throws Rejection
     */
    public function end(Request $request, Actions $actions, string $company, string $version): Response
    {
        $result = $actions->run(Actor::tradesman(strtolower($company), UserContext::active()), new EndRule(strtolower($version)), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return response()->noContent();
    }
}
