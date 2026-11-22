<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;

/**
 * Předaná otázka od zákazníka (#810): kartu Bára položila kvůli zákazníkovi v jeho tahu a odpověď, kterou na ní
 * řemeslník dal, se zákazníkovi předává; kterou odpověď, říká druh návrhu ({@see RelayedAnswerType}). Jedno pravidlo
 * pro navazující tah zákazníka, postřeh ve složce Hlídače (#1216) i podnět po odpovědi (#1218,
 * {@see Events\ProposalSettled}). Původ tahu zná jen port {@see TurnOrigins}, ať Proposals nezávisí na tazích.
 * Čte ve firmě z kontextu volajícího.
 *
 * TODO(#1047): karta z hovoru (režim `phone`) tu není, pravidlo bere jen tah se zákazníkem.
 */
final readonly class RelayedAnswers
{
    public function __construct(private ProposalTypes $types, private TurnOrigins $origins) {}

    /** Má se odpověď z karty předat zákazníkovi? Jen na otázku z jeho tahu; karty z tahu řemeslníka mají cestu do jeho rozhovoru (#761). */
    public function toCustomer(Proposal $proposal): bool
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof RelayedAnswerType && $type->relaysAnswer($proposal) && $this->fromCustomerTurn($proposal);
    }

    /** Založila návrh Bára v tahu se zákazníkem (režim `customer`)? Návrh bez tahu ne. */
    public function fromCustomerTurn(Proposal $proposal): bool
    {
        return $proposal->turn_id !== null && $this->origins->fromCustomer($proposal->turn_id);
    }
}
