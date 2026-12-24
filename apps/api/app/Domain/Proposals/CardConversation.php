<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActorKind;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\ErasesOwnCard;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;

/**
 * Kde má karta místo v rozhovoru řemeslníka a jestli její vyřízení spustí tah v rozhovoru (#761, #777, #802, #823).
 * Jedno místo pro zápis do rozhovoru (`ProposalEntries` v modulu Conversation) i pro podnět z vyřízení
 * ({@see Events\ProposalSettled}): jedna karta, jedna reakce (rozhodnutí orchestrátora k review #1177, zapsané
 * v #1158). Čte ve firmě z kontextu volajícího.
 *
 * Tah spustí neprovedená karta, která má příjemce výsledku a kterou nevyřídil kolega z cizího rozhovoru (#777), karta s odpovědí řečí ({@see SpokenAnswerType::spokenAnswer()}) v rozhovoru toho, kdo ji vyřídil, a karta,
 * na jejíž výsledek čeká tah, který na ni odpověděl ({@see self::awaitedInTurn()}, #1821). Vstupem je výsledek od systému
 * bez věty za něj (ADR 0049 zásady 4 a 5, #1820, #1828); jeho zprávou je jen to, co do karty sám napsal. Když kartu
 * z cizího rozhovoru vyřídí kolega (#777), řekne to vlastníkovi jen věta od Báry a tah nevznikne. Podmínka
 * {@see self::outcomeStartsTurn()} platí pro zápis do rozhovoru (`ProposalEntries`) a tatáž potlačí
 * podnět Hlídače k výsledku ({@see Events\ProposalSettled}).
 */
final readonly class CardConversation
{
    /**
     * Pole vedle uložené odpovědi: odpověď zapsal tah, který na výsledek karty čeká (`answer_card`, #1821, #1809,
     * ADR 0049 zásada 3). Zapisuje ho `Decisions::answerForUser`, jen když to volající řekne
     * (`AnswerCardBySentence::$awaitedInTurn`); čte {@see self::awaitedInTurn()}.
     */
    public const string AWAITED = 'awaited_in_turn';

    public function __construct(
        private TurnOrigins $origins,
        private ProposalSubjects $subjects,
        private ProposalTypes $types,
        private WithdrawnBy $withdrawnBy,
        private DeferredCommands $commands,
    ) {}

    /** Čí rozhovor je místem návrhu: uživatel soukromého subjektu, jinak rozhovor tahu, který návrh založil. */
    public function owner(Proposal $proposal): ?string
    {
        if ($this->privateSubject($proposal)) {
            return strtolower($proposal->subject_id);
        }

        return $proposal->turn_id === null ? null : $this->origins->conversationOwner($proposal->turn_id);
    }

    /**
     * Vznikla karta v tahu rozhovoru parťáka s uživatelem `$userId` (#762)? Jedna definice pro to, co Bára smí vzít zpátky
     * (`withdraw_proposal`), i pro fakt `yours` u čekající věci v podkladech tahu (review #2153 S1): model původ nehádá.
     * Karta bez tahu, z tahu zákazníka, Hlídače nebo z rozhovoru kolegy ne; bez uživatele taky ne.
     */
    public function raisedInConversationOf(Proposal $proposal, ?string $userId): bool
    {
        return $userId !== null && $proposal->turn_id !== null && $this->origins->conversationOwner($proposal->turn_id) === strtolower($userId);
    }

    /**
     * Kdo dostane výsledek karty bez místa v rozhovoru (#802): kdo ji vyřídil. Platí i pro kartu bez tahu, kterou založil kód
     * (strop zpráv, víkendová práce, nepotvrzený termín): ta v žádném rozhovoru nevznikla stejně jako karta z místnosti
     * (ADR 0049 zásada 10, #1819). Karta, kterou nevyřídil člověk, nikdo.
     */
    public function outcomeRecipient(Proposal $proposal): ?string
    {
        return $proposal->turn_id === null || $this->origins->outcomeGoesToDecider($proposal->turn_id) ? $this->decider($proposal) : null;
    }

    /** Vyřídil kartu v rozhovoru `$userId` někdo jiný (#777)? U soukromého subjektu nikdo jiný nemohl. */
    public function byColleague(Proposal $proposal, string $userId): bool
    {
        return ! $this->privateSubject($proposal) && $this->decider($proposal) !== $userId;
    }

    /** Vyřídil kartu z něčího rozhovoru kolega (#777)? Jeho slova pak nejsou slova vlastníka rozhovoru. */
    public function answeredByColleague(Proposal $proposal): bool
    {
        $owner = $this->owner($proposal);

        return $owner !== null && $this->byColleague($proposal, $owner);
    }

    /** Kdo kartu vyřídil; stažení `answered_by` nemá, kdo ji zrušil, říká událost. */
    public function decider(Proposal $proposal): ?string
    {
        return $this->deciders([$proposal])[$proposal->id];
    }

    /**
     * Kdo vyřídil karty `$proposals` ({@see self::decider()}), stažení jedním dotazem do logu pro všechny. Odpovídá
     * jen člen firmy; u stažení se počítají aktéři druhů `$withdrawnBy`.
     *
     * @param  list<Proposal>  $proposals
     * @param  list<ActorKind>  $withdrawnBy  kdo se u stažení počítá ({@see WithdrawnBy::PEOPLE}, {@see WithdrawnBy::MEMBERS})
     * @return array<string, string|null> podle ID karty
     */
    public function deciders(array $proposals, array $withdrawnBy = WithdrawnBy::PEOPLE): array
    {
        $withdrawn = array_values(array_map(fn (Proposal $card) => $card->id, array_filter($proposals, fn (Proposal $card) => $card->answered_by === null)));
        $withdrawers = $this->withdrawnBy->people($withdrawn, $withdrawnBy);
        $deciders = [];
        foreach ($proposals as $card) {
            $person = $card->answered_by ?? $withdrawers[$card->id] ?? null;
            $deciders[$card->id] = $person === null ? null : strtolower($person);
        }

        return $deciders;
    }

    /**
     * Spustí vyřízení karty tah v rozhovoru řemeslníka? Selhání, když má výsledek příjemce a kartu nevyřídil kolega z cizího rozhovoru (#777); u karty z tahu diktátu nebo hledání příjemce není a zůstává podnět Hlídače. Vstupem je výsledek od systému s důvodem, věta za něj
     * potřeba není (#1828), takže i karta, jejíž odpověď zprávou není, neselže potichu (#1819). Jinak jen karta z jeho
     * rozhovoru s odpovědí řečí; úspěch karty bez místa v rozhovoru zůstává bez tahu (#802, „Stav na kartě, žádná bublina“).
     * Odpověď dohody jeho odpověď řečí není ({@see Answer::byAgreement()}, #1613 část C): úspěch karty, kterou vyřídila
     * dohoda, sám tah nespustí. Čeká-li na něj tah, který kartu založil, vezme si ho přes {@see self::awaitedInTurn()};
     * jinak Bára řekla, co dohoda udělá, už v odpovědi, po které dohoda rozhodla (#1611: druhá odpověď jen opakovala první
     * a z „Schváleno“ ve výsledku dělala schválení řemeslníkem, které nebylo).
     */
    public function startsTurn(Proposal $proposal): bool
    {
        $failed = $proposal->outcome === SettlementOutcome::Failed;
        $userId = $this->owner($proposal) ?? ($failed ? $this->outcomeRecipient($proposal) : null);
        $type = $this->types->find($proposal->type);

        // Karta vymazaného člověka (#296) tah nespouští: vyprázdněná karta řemeslníkovi nemá co říct. Karta, která výmaz
        // sama provedla (#1568), ano: Bára mu řekne, že je hotovo.
        return $userId !== null
            && (! $proposal->erased() || $this->erasedByOwnCommand($proposal))
            && $type !== null
            && ! $this->byColleague($proposal, $userId)
            && ($failed || ($type instanceof SpokenAnswerType && ! Answer::byAgreement($proposal->answer ?? []) && $type->spokenAnswer($proposal) !== null));
    }

    /** Vyprázdnil kartu výmaz, který sama úspěšně provedla ({@see ErasesOwnCard})? Jméno příkazu v obsahu po výmazu zůstává. */
    private function erasedByOwnCommand(Proposal $proposal): bool
    {
        $command = data_get($proposal->payload, 'command.type');

        return $proposal->outcome === SettlementOutcome::Approved && is_string($command) && $this->commands->find($command) instanceof ErasesOwnCard;
    }

    /**
     * Dostane řemeslník výsledek karty v rozhovoru jako vstup tahu? Jako {@see self::startsTurn()} a navíc karta, na jejíž
     * výsledek čeká tah ({@see self::awaitedInTurn()}). Jedna podmínka pro zápis do rozhovoru (`ProposalEntries`) i pro
     * potlačení podnětu k výsledku ({@see Events\ProposalSettled}): jedna karta, jedna reakce vůči řemeslníkovi (#1177).
     */
    public function outcomeStartsTurn(Proposal $proposal): bool
    {
        return $this->startsTurn($proposal) || $this->awaitedInTurn($proposal);
    }

    /**
     * Čeká na výsledek karty tah, který na ni odpověděl ({@see self::AWAITED}, odpověď z nástroje `answer_card`, #1821,
     * #1809)? Výsledek si vezme on, nebo spustí další tah (ADR 0049 zásady 3 a 4), i po úspěchu. Karta z jeho rozhovoru,
     * kterou nevyřídil kolega, i karta z místnosti nebo bez tahu, jejíž výsledek jde tomu, kdo ji vyřídil. Platí už před vyřízením
     * a nezávisí na výsledku, takže čekání ({@see self::AWAITED}) i zápis výsledku do rozhovoru stojí na téže podmínce
     * (#1828). Po ťuknutí ani po zavření předání větou (#616) se nečeká a úspěch karty z místnosti zůstává bez tahu (#802).
     */
    public function awaitedInTurn(Proposal $proposal): bool
    {
        if (($proposal->answer[self::AWAITED] ?? null) !== true) {
            return false;
        }
        $owner = $this->owner($proposal);

        return $owner === null ? $this->outcomeRecipient($proposal) !== null : ! $this->byColleague($proposal, $owner);
    }

    private function privateSubject(Proposal $proposal): bool
    {
        return $this->subjects->find($proposal->subject_type)?->ownedBySubjectUser() === true;
    }
}
