<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\AnswerCuesThinkingType;
use App\Domain\Proposals\Types\AnswerWakesThinking;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\WithdrawnBy;

/**
 * Exekutor návrh po rozhodnutí vyřídil: událost v místnosti nebo rozhovoru subjektu, na kterou navazuje další tah parťáka (návrh §2.4).
 *
 * Nad návrhem, který nevyšel (zamítnutý, stažený, neprovedený), se parťák zamyslí (#522); schválený
 * návrh podnět nezaloží. Zodpovězený jen tehdy, když odpověď myšlení potřebuje ({@see self::answerCues()}):
 * - na odpověď čeká myšlení (#1178): druh odpovědí budí ({@see AnswerCuesThinkingType}, otázka ano, potvrzení
 *   oznámení ne) a kartu založil myslící tah ({@see TurnOrigins::fromThinking()});
 * - odpověď na předanou otázku od zákazníka ({@see RelayedAnswers::toCustomer()}, #1218; návrh #1207 oddíl 2.2
 *   bod 2): navazující tah zákazníka ji předá, ale učit se nesmí, a tak se nad místností zamyslí Hlídač, jestli
 *   z ní nenabídne zapamatování. Je to tatáž odpověď, kterou složka ukáže jako postřeh (#1216). Myšlení počká, než
 *   navazující tah skončí; to hlídá stráž podnětů `follow_up_pending` v modulu Hlídače, ne tahle událost.
 * - odpověď, o které to řekne sama karta ({@see AnswerWakesThinking}, #1522): otázka, jestli zákazník zaplatil, držela
 *   připomínku platby, po odpovědi se Bára nad zákazníkem zamyslí znovu. Odpověď najde ve složce.
 * Odpověď na jinou otázku z rozhovoru se zákazníkem nebo s řemeslníkem už navazující tah budí sama, podnět by byl
 * druhé volání modelu. Stažený jen tehdy, když ho stáhl člověk (zakladatel
 * 8. 11. 2026 v PR #675): když parťák sám stáhne nebo nahradí svou otázku (`SupersedeProposal`,
 * `StaleQuestions` u termínů), podnět by ho budil vlastní technickou výměnou. Kdo stáhl, říká
 * aktér události `proposal.withdrawn` ({@see WithdrawnBy}; řeší se až při čtení, typy událostí se
 * s logem sestavují). Nad kým, řekne
 * modul subjektu návrhu ({@see ProposalSubject::cueSubject()}): místnost, zakázka (#1158).
 *
 * Jedna karta, jedna reakce (rozhodnutí orchestrátora k review #1177 S1, zapsané v #1158): když výsledek
 * karty spustí tah v rozhovoru řemeslníka (karta z jeho rozhovoru, #761, neprovedená karta, jejíž
 * výsledek jde tomu, kdo ji vyřídil, i karta bez tahu, #823, #1819, nebo karta, na jejíž výsledek čeká tah, #1821), zareaguje Bára tam
 * a podnět nevznikne. Podmínku sdílí se zápisem do rozhovoru ({@see CardConversation::outcomeStartsTurn()}), ne režim tahu: kartu z cizího rozhovoru vyřízenou
 * kolegou (#777) vlastník dostane jen jako větu, tah nevznikne, a podnět proto ano.
 * Neplatí to pro zprávu, která měla zákazníkovi odpovědět a z karty neodešla ({@see RelayedAnswers::answerNotSent()}, #1819):
 * tah řemeslníka se zeptá, co dál, ale když řemeslník mlčí, zákazník čeká bez odpovědi. Podnět proto vznikne vždy a stráž
 * `unsent_answer` v modulu Hlídače mu dá čas; Hlídač pak posoudí, jestli zákazník ještě čeká.
 *
 * Karta, kterou vyprázdnil výmaz člověka ({@see Proposal::erased()}), podnět nezaloží, ani když ji výmaz stáhl za
 * řemeslníka nebo se po něm neprovedla: její zakázka už může patřit jinému zákazníkovi (#1570).
 */
final class ProposalSettled implements Cueing
{
    /** Výsledky, nad kterými se parťák zamyslí vždy (odpověď jen podle {@see self::answerCues()}); podnět dává subjekt karty. */
    private const array CUES = [SettlementOutcome::Declined, SettlementOutcome::Withdrawn, SettlementOutcome::Failed];

    public function name(): string
    {
        return 'proposal.settled';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return [
            'subject_id' => Field::id(),
            'outcome' => Field::oneOf(...SettlementOutcome::cases()),
            'step_id' => Field::id()->nullable(),
        ];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{outcome: string} $payload schéma typu události */
        $payload = $event->payload;
        $outcome = SettlementOutcome::from($payload['outcome']);
        $answered = $outcome === SettlementOutcome::Answered;
        if ((! $answered && ! in_array($outcome, self::CUES, true)) || ($outcome === SettlementOutcome::Withdrawn && app(WithdrawnBy::class)->person($event->aggregateId) === null)) {
            return null;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        return $proposal === null || $proposal->erased() || ($answered && ! $this->answerCues($proposal)) || $this->toldInConversation($proposal, $answered)
            ? null
            : app(ProposalSubjects::class)->find($proposal->subject_type)?->cueSubject($proposal->subject_id);
    }

    /**
     * Dostane výsledek karty řemeslník v rozhovoru jako vstup tahu ({@see CardConversation::outcomeStartsTurn()}, tatáž
     * podmínka jako zápis do rozhovoru)? Pak by mu podnět řekl totéž podruhé (#1177). Výjimkou je odpověď předávaná
     * zákazníkovi (#1218): myšlení ji nebudí kvůli výsledku, ale kvůli zapamatování po předání, a to zůstává. Druhou výjimkou
     * je odpověď zákazníkovi, která z karty neodešla (#1819): myšlení přijde až po čase a hlídá, jestli zákazník ještě čeká.
     */
    private function toldInConversation(Proposal $proposal, bool $answered): bool
    {
        return app(CardConversation::class)->outcomeStartsTurn($proposal)
            && ! ($answered ? app(RelayedAnswers::class)->toCustomer($proposal) : app(RelayedAnswers::class)->answerNotSent($proposal));
    }

    /**
     * Potřebuje myšlení odpověď na tuhle kartu? Čeká na ni (druh odpovědí budí a kartu založil myslící tah, #1178),
     * řekne to karta sama ({@see AnswerWakesThinking}, #1522), nebo je to odpověď na předanou otázku od zákazníka (#1218).
     */
    private function answerCues(Proposal $proposal): bool
    {
        $type = app(ProposalTypes::class)->find($proposal->type);
        $awaited = $type instanceof AnswerCuesThinkingType && $proposal->turn_id !== null && app(TurnOrigins::class)->fromThinking($proposal->turn_id);
        $wakes = $type instanceof AnswerWakesThinking && $type->answerWakesThinking($proposal->payload, $proposal->answer ?? []);

        return $awaited || $wakes || app(RelayedAnswers::class)->toCustomer($proposal);
    }
}
