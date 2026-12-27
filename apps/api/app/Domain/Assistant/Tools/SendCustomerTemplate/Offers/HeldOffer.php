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
     * Dostal zákazník po okamžiku `$since` k témuž záznamu z `$ids` zprávu téhož účelu, nebo na odeslání čeká? Karta, která
     * vznikla před ní, už neplatí: řemeslník by jejím schválením poslal totéž podruhé (#2479). Čte ve firmě volajícího.
     *
     * @param  array<string, string>  $ids
     */
    public function sentSince(array $ids, CarbonInterface $since): bool;
}
