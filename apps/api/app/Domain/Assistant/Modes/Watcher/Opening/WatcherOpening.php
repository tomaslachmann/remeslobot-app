<?php

namespace App\Domain\Assistant\Modes\Watcher\Opening;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Opening\OpeningBrief;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Představení, kterým začne zpráva Hlídače zákazníkovi subjektu ({@see WatcherMode::context()}, #2033): vlastní text
 * (`write_customer`) model píše celý i s pozdravem, takže musí vědět, kdy před něj kód přidá oznámení AI, stejnou větou
 * jako odpověď v rozhovoru ({@see OpeningBrief}). Místnost je ta, kam zpráva půjde: místnost ze složky subjektu, jinak
 * místnost zákazníka. Člověk, který místnost ještě nemá (vznikne až ve volání nástroje, `TemplateDraft::reachableFocus()`,
 * #1936), nikdy nepsal ani nic nedostal: představení je dlužné vždy a s firmou, když mu jde napsat. Jinak je kanál ten,
 * kterým zahajovaná zpráva odejde ({@see InitiatedChannel}), o oznámení platí totéž pravidlo jako při převzetí
 * ({@see AiDisclosure::owedIn()}) a jeho text je týž ({@see FirstContact::opening()}).
 */
final readonly class WatcherOpening
{
    public function __construct(
        private TemplateDraft $drafts,
        private PersonContact $contact,
        private InitiatedChannel $channel,
        private FirstContact $firstContact,
    ) {}

    /** Věta o představení pro tah `$turn`; `null`, když subjekt nemá zákazníka nebo zprávu představení nezačne. */
    public function of(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): ?string {
            $focus = $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId);
            $person = $focus['person_id'] ?? null;
            $room = $focus['room_id'] ?? ($person === null ? null : RoomCustomer::roomIdOfPerson($person));

            return OpeningBrief::of($this->owed($person, $room) ? $this->firstContact->opening($turn->companyId, $room) : null);
        });
    }

    /** Začne zprávu člověku `$person` do místnosti `$room` představení? */
    private function owed(?string $person, ?string $room): bool
    {
        if ($room === null) {
            return $person !== null && $this->contact->offer($person)->replyChannel !== null;
        }
        $channel = $this->channel->of($room);

        return $channel !== null && AiDisclosure::owedIn($room, $channel);
    }
}
