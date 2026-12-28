<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Stops\InitiatedActs;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;

/**
 * Pojistky vlastní zprávy Báry z rozhovoru s řemeslníkem ({@see TradesmanWriting}, #1997), které se čtou z databáze před
 * kontrolou tvrzení. Každá jen ptá existující pravidlo, žádné vlastní nemá:
 *
 * - zákaz kontaktu a dohoda „nikdy nezahajuj“ platí pro text Báry vždy, i na pokyn řemeslníka: stejné pravidlo jako pro
 *   původ `assistant` ({@see CustomerStop::refusal()}, {@see CustomerStop::agreement()}; rozhodl orchestrátor 16. 12. 2026,
 *   zakladatel výslovně uvolnil jen strop a tiché hodiny);
 * - zpráva z vlastní iniciativy (bez pokynu řemeslníka) drží tiché hodiny a denní strop jako u Hlídače
 *   ({@see QuietHours::heldUntil()}, {@see InitiatedLimit::sentOn()}); tady se jen odmítne dřív, ať model ví proč;
 * - nejvýš jedna zpráva témuž zákazníkovi za tah, odeslaná i ke schválení.
 *
 * Čte ve firmě tahu z `CompanyContext::run()` volajícího.
 */
final readonly class TradesmanStops
{
    /** Kód odmítnutí: zpráva z vlastní iniciativy mimo okno zpráv. */
    public const string QUIET = 'quiet';

    /** Kód odmítnutí: zpráva z vlastní iniciativy nad denním stropem. */
    public const string CAP = 'cap';

    /** Čím je zákazník v tahu obsloužený ({@see handedTo()}): zpráva je zařazená. */
    public const string HANDED_MESSAGE = 'message';

    /** Čím je zákazník v tahu obsloužený ({@see handedTo()}): zpráva čeká na souhlas řemeslníka. */
    public const string HANDED_CARD = 'card';

    public function __construct(private MessageOrigins $origins, private InitiatedLimit $limit, private TurnJournal $journal, private ContactThread $thread) {}

    /**
     * Zákaz kontaktu nebo „nikdy nezahajuj“ u zákazníka místnosti `$room` a u lidí v `$also` ({@see StopPeople}), nebo `null`, pro zprávu
     * nástroje termínů (složil ji kód o záznamu, {@see InitiatedActs::composed()}). Drží ji zákaz na jakékoli téma; se zakázkou `$jobId`, o které zpráva mluví, i dohoda na
     * jejím rozsahu (#260 b2). Zpráva ji nese dál, takže zařazení i převzetí rozhodnou stejně (#137).
     *
     * @param  list<string>  $also
     */
    public function forbidden(string $room, ?string $jobId, array $also = []): ?CustomerStop
    {
        return $this->refused($room, $also)
            ?? CustomerStop::agreement($this->origins->of(InitiatedBy::Assistant), app(InitiatedActs::class)->composed($room, null, $jobId, $also));
    }

    /**
     * Zákaz kontaktu u zákazníka místnosti `$room` a u lidí v `$also`, nebo `null`: „nepište mi“ řekl zákazník a dohody
     * řemeslníka o něm nerozhodují.
     *
     * @param  list<string>  $also
     */
    public function refused(string $room, array $also = []): ?CustomerStop
    {
        return CustomerStop::refusal($room, $this->origins->of(InitiatedBy::Assistant), $also);
    }

    /** Tiché hodiny nebo denní strop pro zprávu z vlastní iniciativy do místnosti `$room`: kód, nebo `null`. */
    public function ownInitiative(string $room): ?string
    {
        $company = Company::current();
        // Jedno čtení hodin databáze jako při zařazení a převzetí (#756 A5).
        $now = app(RoomTimeline::class)->clock();
        try {
            // Z kontejneru až tady: `QuietHours` drží scoped kalendář svátků, v konstruktoru by ho singleton tahu podržel napříč joby.
            $held = app(QuietHours::class)->heldUntil($company, $now, InitiationWindow::of($company), null) !== null;
        } catch (Rejection) {
            $held = true;
        }
        if ($held) {
            return self::QUIET;
        }

        return $this->limit->sentOn($room, (string) $company->timezone->localDate($now)) >= InitiatedLimit::PER_DAY ? self::CAP : null;
    }

    /**
     * Čím je příjemce `$personId` v místnosti `$room` (zákazník, nebo jeho kontaktní osoba, #137) v tahu už obsloužený z jiného volání `write_customer`: odchozí zprávy přijaly
     * zprávu ({@see self::HANDED_MESSAGE}), nebo vznikla karta se zprávou do ní, která čeká na souhlas
     * ({@see self::HANDED_CARD}, #2072); jinak `null`. Karta se zprávou z jiného nástroje se
     * nepočítá, ani karta, kterou Bára v tahu vzala zpátky: po ní nic nečeká a nové znění smí jít, ale jen ke schválení
     * ({@see withdrawnUnseen()}; živě #2311 kolo 4).
     */
    public function handedTo(ToolRun $run, string $room, ?string $personId): ?string
    {
        $earlier = $this->earlierKeys($run);
        if ($earlier === []) {
            return null;
        }
        $sent = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->whereIn('idempotency_key', $earlier)->where('direction', MessageDirection::Outbound)->get()
            ->contains(fn (RoomMessage $message): bool => $this->thread->goesTo($room, $message->reply_to_id, $personId));
        if ($sent) {
            return self::HANDED_MESSAGE;
        }

        return array_any($this->cardsTo($earlier, $room, $personId), fn (Proposal $card): bool => $card->status !== ProposalStatus::Withdrawn) ? self::HANDED_CARD : null;
    }

    /**
     * Vzala Bára poslední kartu se svou zprávou příjemci `$personId` z tohoto rozhovoru zpátky dřív, než o ní řemeslník mohl
     * rozhodnout: v témž tahu, ve kterém vznikla, ať je to tenhle tah, nebo dřívější? Další znění pak jde vždy ke schválení
     * (review #2311 kolo 4 B1, kolo 5 L1): kontrola je model a podruhé může totéž znění pustit, a nález, o kterém on
     * nerozhodl, nesmí zmizet jen stažením. Platí, dokud nerozhodne o další kartě témuž příjemci. Karta vzatá zpátky až
     * v dalším tahu („Ano, ale…“) se nepočítá, tam už promluvil on. Čte se ze záznamů příkazů, čas ani text se neporovnává.
     */
    public function withdrawnUnseen(ToolRun $run, string $room, ?string $personId): bool
    {
        $conversation = app(CardConversation::class);
        $last = app(WaitingOwnText::class)->latest($room, $personId, fn (Proposal $card): bool => $conversation->raisedInConversationOf($card, $run->actor()->id));
        if ($last === null || $last->status !== ProposalStatus::Withdrawn) {
            return false;
        }
        $turn = TurnRecord::query()->findOrFail($last->turn_id)->turn();

        return array_any(
            $this->journal->steps($turn)->callKeys(WithdrawProposalTool::NAME),
            fn (string $key): bool => (app(Actions::class)->completed($run->actor(), WithdrawProposal::class, $key)->data['proposal_id'] ?? null) === $last->id,
        );
    }

    /**
     * @param  list<string>  $keys  klíče volání `write_customer`
     * @return list<Proposal> karty se zprávou příjemci `$personId` v místnosti `$room` z těch volání
     */
    private function cardsTo(array $keys, string $room, ?string $personId): array
    {
        return array_values(Proposal::query()->where('subject_type', RoomSubject::NAME)->whereIn('subject_id', RoomRedirect::merged($room))->whereIn('idempotency_key', $keys)->get()
            ->filter(fn (Proposal $card): bool => $this->thread->goesTo($room, WaitingOwnText::replyTo($card), $personId))->all());
    }

    /** @return list<string> klíče ostatních volání `write_customer` tohoto tahu */
    private function earlierKeys(ToolRun $run): array
    {
        return array_values(array_diff($this->journal->steps($run->turn)->callKeys(WriteCustomerTool::NAME), [$run->idempotencyKey]));
    }
}
