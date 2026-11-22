<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Guards;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;

/**
 * Pojistky zprávy ze šablony z myšlení před odesláním (#227, vyčleněné z nástroje v review #1286 L6): nic v režimu
 * „mluvím jen já“ (tah smí jen otázku a oznámení řemeslníkovi), nic nad tvrdým stropem útraty (zakladatel u #196)
 * a stejná šablona témuž zákazníkovi nejvýš jednou za den, ani když na ni zatím jen čeká karta řemeslníkovi (review #1314
 * L1: dva tahy nezaloží dvě stejné karty, ani nepošlou zprávu vedle čekající karty). Nejvýš jednu zprávu nebo kartu na
 * tah hlídá nástroj sám.
 *
 * „Jednou za den“ se čte bez zámku: dva souběžné tahy různých subjektů téhož zákazníka (místnost a zakázka) by v
 * krátkém okně mohly zařadit dvě stejné šablony; strop 3 zahájených zpráv denně platí i tak. Strop a hodiny se berou
 * z kontejneru až při volání: nástroj drží registr, který žije celý běh workeru (`TurnToolsGraphTest`). Stejně registr
 * přeověření (review #1349 L3): přeověření `offered_slots_taken` drží kalendář se scoped svátky.
 */
final readonly class TemplateGuards
{
    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník (režim „mluvím jen já“), z přemýšlení mu nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením.';

    public const string OVER_CAP = 'Útrata firmy dnes přešla tvrdý strop: zákazníkovi z přemýšlení nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením, nebo mlč.';

    public const string SAME_TODAY = 'Šablonu %s dostal tenhle zákazník dnes už jednou, druhá neodejde.';

    public const string CARD_WAITS = 'Na zprávu se šablonou %s tomuhle zákazníkovi už u řemeslníka čeká karta; druhá nevznikne a zpráva bez ní neodejde.';

    /**
     * Proč zpráva se šablonou `$template` do místnosti `$room` z myšlení neodejde, nebo `null`. Čte ve firmě tahu.
     * Stejná šablona téhož dne se počítá v jakémkoli stavu: zprávu, kterou řemeslník vrátil nebo strop stáhl, tah
     * ten den znovu neposílá. Jen zpráva, kterou přeověření stáhlo, protože její obsah přestal platit, se nepočítá
     * ({@see Rechecks::withoutStale()}): omluvu s časem, který mezitím obsadili, nahradí omluva s jinými časy hned
     * (review #1349 S2).
     */
    public function refusal(AssistantTurn $turn, string $room, string $template): ?string
    {
        if (CustomerStop::silent($room, allowedWhenSilent: false) !== null) {
            return self::SILENT;
        }
        if (app(SpendingCap::class)->state($turn->companyId) === SpendingCapState::Hard) {
            return self::OVER_CAP;
        }
        if (RoomSubject::openIn($room)->where('payload->command->type', CustomerReplyCommand::NAME)->where('payload->command->input->reply->template', $template)->exists()) {
            return sprintf(self::CARD_WAITS, $template);
        }
        $today = (string) Company::current()->timezone->localDate(app(RoomTimeline::class)->clock());
        $sentToday = app(Rechecks::class)->withoutStale(RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->where('direction', MessageDirection::Outbound)
            ->where('template', $template)->where('initiated_by', InitiatedBy::Assistant)->where('local_date', $today))->exists();

        return $sentToday ? sprintf(self::SAME_TODAY, $template) : null;
    }
}
