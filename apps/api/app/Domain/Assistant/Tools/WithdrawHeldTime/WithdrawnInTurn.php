<?php

namespace App\Domain\Assistant\Tools\WithdrawHeldTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Support\Tenancy\CompanyContext;

/**
 * Termíny, které tah stáhl za zákazníka (#1210): ze stavu kroků tahu, tedy z příkazů, které v tahu provedla volání
 * `withdraw_held_time` bez chyby, ne z textu. Jediné místo, kde se to zjišťuje: nástroj podle toho pozná druhé volání
 * k témuž termínu a konec tahu ({@see TurnEnquiryCards}), že pro zakázku takového termínu nemá zakládat kartu poptávky
 * (rozhodnutí orchestrátora z 21. 11. 2026 k review #1266, S2: „Řemeslník dostane jen jednu větu.“).
 */
final readonly class WithdrawnInTurn
{
    public function __construct(private TurnJournal $journal, private Actions $actions) {}

    /**
     * Termíny stažené v tahu `$turn`, od prvního stažení. Čte ve firmě tahu.
     *
     * @return list<Appointment>
     */
    public function of(AssistantTurn $turn): array
    {
        $actor = Actor::assistant($turn->companyId);
        $ids = [];
        foreach ($this->journal->steps($turn)->invocations(WithdrawHeldTimeTool::NAME) as $invocation) {
            $id = $this->actions->outcomeOf($actor, $invocation)?->data['appointment_id'] ?? null;
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids === [] ? [] : CompanyContext::run($turn->companyId, fn (): array => array_values(array_filter(
            array_map(fn (string $id) => Appointment::query()->find($id), array_unique($ids)),
        )));
    }
}
