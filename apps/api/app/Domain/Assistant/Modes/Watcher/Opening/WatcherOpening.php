<?php

namespace App\Domain\Assistant\Modes\Watcher\Opening;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Opening\OpeningBrief;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Představení, kterým začne zpráva Hlídače zákazníkovi subjektu ({@see WatcherMode::context()}, #2033): vlastní text
 * (`write_customer`) model píše celý i s pozdravem, takže musí vědět, kdy před něj kód přidá oznámení AI, stejnou větou
 * jako odpověď v rozhovoru ({@see OpeningBrief}). Kanál je ten, kterým zpráva Hlídače půjde: první zpráva na zapsaný
 * kontakt ({@see PersonContact::firstChannel()}), jinak psaná odpověď na poslední zprávu zákazníka
 * ({@see CustomerOutbox::writtenReplyChannel()}); o oznámení platí totéž pravidlo jako při převzetí
 * ({@see AiDisclosure::owedIn()}) a jeho text je týž ({@see FirstContact::opening()}).
 *
 * TODO(#1997): zahajovaná zpráva jde kanálem přání zákazníka (#1996), věta i kontrola zprávy Hlídače berou kanál
 * poslední zprávy zákazníka.
 */
final readonly class WatcherOpening
{
    public function __construct(
        private SendCustomerTemplateTool $tool,
        private PersonContact $contact,
        private CustomerOutbox $outbox,
        private RoomTimeline $timeline,
        private FirstContact $firstContact,
    ) {}

    /** Věta o představení pro tah `$turn`; `null`, když subjekt nemá zákazníka nebo zprávu představení nezačne. */
    public function of(AssistantTurn $turn): ?string
    {
        $room = $this->tool->room($turn);

        return $room === null ? null : CompanyContext::run($turn->companyId, function () use ($turn, $room): ?string {
            $channel = $this->contact->firstChannel($room) ?? $this->replyChannel($room);

            return OpeningBrief::of($channel === null || ! AiDisclosure::owedIn($room, $channel) ? null : $this->firstContact->opening($turn->companyId, $room));
        });
    }

    /** Kanál psané odpovědi na poslední zprávu zákazníka v místnosti `$room`; `null`, když žádná není. */
    private function replyChannel(string $room): ?string
    {
        $input = $this->timeline->replyInput($room, null);

        return $input === null ? null : $this->outbox->writtenReplyChannel($room, $input->id);
    }
}
