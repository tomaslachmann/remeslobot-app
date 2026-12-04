<?php

namespace App\Domain\Assistant\Tools\WithdrawHeldTime;

use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Internal\TurnResults;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Support\Tenancy\CompanyContext;

/**
 * Termíny, které tah stáhl nebo zrušil za zákazníka (#1210, #1605): ze stavu kroků tahu, tedy z příkazů, které v tahu provedla
 * volání `withdraw_held_time` a `cancel_agreed_time` bez chyby ({@see TurnResults}), ne z textu. U zrušeného domluveného
 * termínu platí totéž rozhodnutí: řemeslník dostane jen větu o zrušení, ne novou kartu poptávky (rozhodnutí implementace
 * #1605). Jediné místo, kde se to zjišťuje: nástroj podle toho pozná druhé volání k témuž termínu a konec tahu ({@see TurnEnquiryCards}), že pro zakázku takového termínu nemá zakládat kartu poptávky
 * (rozhodnutí orchestrátora z 21. 11. 2026 k review #1266, S2: „Řemeslník dostane jen jednu větu.“).
 */
final readonly class WithdrawnInTurn
{
    public function __construct(private TurnResults $results) {}

    /**
     * Termíny stažené nebo zrušené v tahu `$turn`, od prvního. Čte ve firmě tahu.
     *
     * @return list<Appointment>
     */
    public function of(AssistantTurn $turn): array
    {
        $ids = array_values(array_filter(array_map(fn (Result $result) => $result->data['appointment_id'] ?? null, [
            ...$this->results->of($turn, WithdrawHeldTimeTool::NAME),
            ...$this->results->of($turn, CancelAgreedTimeTool::NAME),
        ]), is_string(...)));

        return $ids === [] ? [] : CompanyContext::run($turn->companyId, fn (): array => array_values(array_filter(
            array_map(fn (string $id) => Appointment::query()->find($id), array_unique($ids)),
        )));
    }
}
