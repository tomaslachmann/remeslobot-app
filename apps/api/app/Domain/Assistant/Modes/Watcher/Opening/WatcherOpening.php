<?php

namespace App\Domain\Assistant\Modes\Watcher\Opening;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Opening\OpeningBrief;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Představení, kterým začne zpráva Hlídače zákazníkovi subjektu ({@see WatcherMode::context()}, #2033): vlastní text
 * (`write_customer`) model píše celý i s pozdravem, takže musí vědět, kdy před něj kód přidá oznámení AI, stejnou větou
 * jako odpověď v rozhovoru ({@see OpeningBrief}). Místnost je ta, kam zpráva půjde: místnost ze složky subjektu, jinak
 * místnost zákazníka. Člověk, který místnost ještě nemá (vznikne až ve volání nástroje, `TemplateDraft::reachableFocus()`,
 * #1936), dostane větu pro člověka bez místnosti ({@see OpeningBrief::ofPerson()}); jinak rozhodne pravidlo pro místnost,
 * sdílené s tahem řemeslníka ({@see OpeningBrief::ofRoom()}).
 */
final readonly class WatcherOpening
{
    public function __construct(private TemplateDraft $drafts) {}

    /** Věta o představení pro tah `$turn`; `null`, když subjekt nemá zákazníka nebo zprávu představení nezačne. */
    public function of(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): ?string {
            $focus = $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId);
            $person = $focus['person_id'] ?? null;
            $room = $focus['room_id'] ?? ($person === null ? null : RoomCustomer::roomIdOfPerson($person));
            if ($room !== null) {
                return OpeningBrief::ofRoom($turn->companyId, $room);
            }

            return $person === null ? null : OpeningBrief::ofPerson($turn->companyId, $person);
        });
    }
}
