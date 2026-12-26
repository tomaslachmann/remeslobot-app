<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Holds;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\HeldOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Rooms\Outbound\Returned\ReturnedQuestions;

/**
 * Proč zpráva ze šablony teď nepůjde, i když její tvrzení platí. Drží ji nabídka sama ({@see HeldOffer}), nebo na dřívější
 * zprávu z téže šablony, která kvůli změně neodešla, čeká u řemeslníka otázka po vrácené změně ({@see ReturnedQuestions},
 * #2448): druhá zpráva o tomtéž vedle ní nevznikne, ať ji navrhuje myšlení, nebo ji schvaluje karta. Druhé platí pro
 * každou šablonu, podle šablony ani podle druhu věci se tu nevětví.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class TemplateHolds
{
    /** Pro model. TODO(#746): text pro model bez evalu. */
    public const string RETURNED_QUESTION_WAITS = 'Řemeslník má u sebe otázku, jestli zákazníkovi poslat zprávu z této šablony, která dřív kvůli změně neodešla. Dokud na ni neodpoví, další taková nepůjde; nic neodešlo.';

    public function __construct(private ReturnedQuestions $returned) {}

    /**
     * Důvod pro model, nebo `null`. Čte ve firmě volajícího.
     *
     * @param  Focus  $focus
     */
    public function of(TemplateOffer $offer, array $focus): ?string
    {
        $held = $offer instanceof HeldOffer ? $offer->held($focus) : null;
        if ($held !== null || $focus['room_id'] === null) {
            return $held;
        }

        return $this->returned->waitOn($focus['room_id'], $offer->name()) ? self::RETURNED_QUESTION_WAITS : null;
    }
}
