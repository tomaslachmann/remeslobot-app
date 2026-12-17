<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Context\Opening\OpeningBrief;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RepeatedCalls\Fingerprint;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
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
 * - představení při prvním kontaktu: model dostane tutéž větu jako Hlídač ({@see OpeningBrief::ofRoom()}) jednou za tah
 *   a zákazníka a zprávu přepíše;
 * - nejvýš jedna zpráva témuž zákazníkovi za tah, odeslaná i ke schválení.
 *
 * Čte ve firmě tahu z `CompanyContext::run()` volajícího.
 */
final readonly class TradesmanStops
{
    /** Kód odmítnutí: zákazník nechce, aby mu Bára sama psala. */
    public const string REFUSED = 'refused';

    /** Kód odmítnutí: dohoda „nikdy nezahajuj“. */
    public const string NEVER = 'never';

    /** Kód odmítnutí: zpráva z vlastní iniciativy mimo okno zpráv. */
    public const string QUIET = 'quiet';

    /** Kód odmítnutí: zpráva z vlastní iniciativy nad denním stropem. */
    public const string CAP = 'cap';

    /** Čím je zákazník v tahu obsloužený ({@see handedTo()}): zpráva je zařazená. */
    public const string HANDED_MESSAGE = 'message';

    /** Čím je zákazník v tahu obsloužený ({@see handedTo()}): zpráva čeká na souhlas řemeslníka. */
    public const string HANDED_CARD = 'card';

    public function __construct(private MessageOrigins $origins, private InitiatedLimit $limit, private TurnJournal $journal) {}

    /** Zákaz kontaktu nebo „nikdy nezahajuj“ u zákazníka místnosti `$room`: kód, nebo `null`. */
    public function forbidden(string $room, ?string $topic): ?string
    {
        $assistant = $this->origins->of(InitiatedBy::Assistant);
        $stop = CustomerStop::refusal($room, $assistant) ?? CustomerStop::agreement($room, $assistant, CustomerStop::agreementTopic(null, $topic));

        return match ($stop?->reason) {
            null => null,
            ClaimMessage::CONTACT_REFUSED => self::REFUSED,
            default => self::NEVER,
        };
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
     * Upozornění na představení, které model dostane místo odeslání, než zprávu do místnosti `$room` pošle poprvé: text
     * s větou {@see OpeningBrief::ofRoom()}, jen když zprávu představení začne a tah ho tomuhle zákazníkovi ještě nevrátil
     * (otisk výsledku v deníku tahu, {@see Fingerprint::result()}); jinak `null`.
     */
    public function opening(ToolRun $run, string $room): ?string
    {
        $brief = OpeningBrief::ofRoom($run->turn->companyId, $room);
        if ($brief === null) {
            return null;
        }
        $text = sprintf(TradesmanWriting::OPENING, $room, $brief);
        $returned = Fingerprint::result(ToolOutcome::error($text));
        foreach ($this->journal->steps($run->turn)->toolResults() as $step) {
            if ($step->tool_name === WriteCustomerTool::NAME && $step->result_hash === $returned) {
                return null;
            }
        }

        return $text;
    }

    /**
     * Čím je zákazník místnosti `$room` v tahu už obsloužený z jiného volání `write_customer`: odchozí zprávy přijaly
     * zprávu ({@see self::HANDED_MESSAGE}), nebo vznikla karta se zprávou do ní, která čeká na souhlas
     * ({@see self::HANDED_CARD}, #2072); jinak `null`. Karta se zněním z jiného nástroje (`draft_customer_message`) se
     * nepočítá.
     */
    public function handedTo(ToolRun $run, string $room): ?string
    {
        $earlier = $this->earlierKeys($run);
        if ($earlier === []) {
            return null;
        }
        $rooms = RoomRedirect::merged($room);
        if (RoomMessage::query()->whereIn('room_id', $rooms)->whereIn('idempotency_key', $earlier)->where('direction', MessageDirection::Outbound)->exists()) {
            return self::HANDED_MESSAGE;
        }

        return Proposal::query()->where('subject_type', RoomSubject::NAME)->whereIn('subject_id', $rooms)->whereIn('idempotency_key', $earlier)->exists()
            ? self::HANDED_CARD : null;
    }

    /** @return list<string> klíče ostatních volání `write_customer` tohoto tahu */
    private function earlierKeys(ToolRun $run): array
    {
        return array_values(array_diff($this->journal->steps($run->turn)->callKeys(WriteCustomerTool::NAME), [$run->idempotencyKey]));
    }
}
