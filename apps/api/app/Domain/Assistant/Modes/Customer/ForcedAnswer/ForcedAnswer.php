<?php

namespace App\Domain\Assistant\Modes\Customer\ForcedAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnAnswer;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\InternalCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/** Pravidla vynucené odpovědi režimu zákazník (#1070): smí tah bez odpovědi dostat ještě jedno volání se schématem `reply_customer`? */
final readonly class ForcedAnswer
{
    public function __construct(
        private CustomerOutbox $outbox,
        private TurnJournal $journal,
    ) {}

    /**
     * Smí tah bez odpovědi dostat vynucené volání? Ne po předání, i když šablonu předání odchozí zprávy odmítly
     * (otázka předání z tahu, nebo odkaz odpovědi na předání, které už čeká, review #1077), ani po kartě schválení,
     * na kterou zákazník čeká (#630, i stažené): věc je u řemeslníka a další text by šel mimo ně. Ne v navazujícím
     * tahu: schéma odpovědi neumí `skip_customer_reply` ({@see SkipCustomerReplyTool}, rozhodnutí manažera
     * 14. 11. 2026). A ne v místnosti bez člověka, která nemá kudy odepsat: volání by zaplatilo odpověď, která
     * neodejde. Kudy odepsat má, vynucuje se: Bára se zeptá, s kým mluví (#478, zakladatel: „Zeptá se, pak
     * navrhne“; dnes takový kanál není, {@see CustomerOutbox::answersUnknown()}). V režimu „mluvím jen já“ se vynucuje: odpověď
     * z vynuceného volání jde řemeslníkovi na kartu jako každá jiná (#1071).
     * Výjimky pro předání a odkaz `reply_customer` jsou druhá linie: tah, který skončil voláním, jádro nevynucuje
     * samo ({@see TurnAnswer::ask()}), takže rozhodují jen u textového konce (obnova po pádu, karta z jiného nástroje).
     * Zdroje a předání se berou z kontejneru až tady: přes subjekty tahu drží registr režimů.
     */
    public function forcesAnswer(AssistantTurn $turn): bool
    {
        return ! app(TurnSources::class)->of($turn)->followsUp()
            && ! app(TurnHandoff::class)->exists($turn)
            && $this->journal->steps($turn)->pendingQuestions(ReplyCustomerTool::NAME) === []
            && CompanyContext::run($turn->companyId, fn (): bool => (RoomCustomer::of($turn->subjectId) !== null || $this->outbox->answersUnknown($turn->subjectId))
                && ! $this->cardAnswers($turn));
    }

    /**
     * Je v tahu karta, na kterou zákazník čeká (#630)? Karta s příkazem, o kterém zákazník neví ({@see InternalCommand},
     * přiřazení místnosti, #478), vynucenou odpověď nevypne: tah po návrhu i bez něj skončí stejně, takže z chování
     * neznámý nepozná, jestli kandidát byl. Nečitelný příkaz se počítá jako karta, na kterou čeká (dřívější chování).
     * Registr příkazů z kontejneru až tady, kvůli pořadí sestavení.
     */
    private function cardAnswers(AssistantTurn $turn): bool
    {
        $commands = app(DeferredCommands::class);

        return Proposal::query()->where('turn_id', $turn->id)->where('type', ApprovalType::NAME)->get(['payload'])
            ->contains(function (Proposal $card) use ($commands): bool {
                $call = $card->payload['command'] ?? null;
                $name = is_array($call) ? ($call['type'] ?? null) : null;
                $command = is_string($name) ? $commands->find($name) : null;

                return ! $command instanceof InternalCommand;
            });
    }
}
