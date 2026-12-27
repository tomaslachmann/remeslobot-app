<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Proposals\Proposal;
use Carbon\CarbonInterface;

/**
 * Nabídka šablony, kterou může něco dočasně podržet, i když její tvrzení platí (#1522: připomínka platby čeká, až
 * řemeslník odpoví na otázku, jestli zákazník zaplatil). Až důvod pomine, jde poslat beze změny. Jádro nástroje se podle
 * šablony nevětví, jen se zeptá, jestli ji nabídka má, jako u {@see LinkedOffer}.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
interface HeldOffer extends TemplateOffer
{
    /**
     * Proč zpráva zákazníkovi z ohniska `$focus` teď neodejde (text pro model), nebo `null`. Čte ve firmě volajícího.
     *
     * @param  Focus  $focus
     */
    public function held(array $focus): ?string;

    /**
     * Otázka, která u řemeslníka čeká a rozhoduje o zprávě k témuž záznamu z `$ids` (#2479: zastavená připomínka po stornu
     * platby), nebo `null`. Dokud čeká, myšlení novou zprávu nezačne; kartu, která už vznikla, řemeslník schválit smí.
     * Čte ve firmě volajícího.
     *
     * @param  array<string, string>  $ids
     */
    public function waitingQuestion(array $ids): ?Proposal;

    /**
     * Proč neplatí karta, která vznikla v okamžiku `$since`, když zákazník po něm k témuž záznamu z `$ids` dostal zprávu
     * téhož účelu nebo taková na odeslání čeká (schválením by odešlo totéž podruhé, #2479); jinak `null`. Důvod čte
     * řemeslník u schválené karty. Čte ve firmě volajícího.
     *
     * @param  array<string, string>  $ids
     */
    public function supersededSince(array $ids, CarbonInterface $since): ?string;
}
