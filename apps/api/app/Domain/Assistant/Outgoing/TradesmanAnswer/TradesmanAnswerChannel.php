<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Reads\MeasuredReads;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Internal\ReturnedAnswer;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\ReturnTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Recall\Recollections;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď řemeslníkovi v rozhovoru (#923, #1717): text na konci tahu, ne volání nástroje. Pokusy jsou vrácené
 * odpovědi tahu ({@see ReturnTally}): nález a jeden další pokus ({@see TurnFinish::retry()}), pak řemeslník dostane
 * větu bez částky.
 *
 * Částka peněz v odpovědi musí mít oporu ve výsledku nástroje z téhož tahu, ve výsledku nástroje z dřívějšího tahu,
 * který tah dostal v paměti nástrojů a jehož záznam se od té doby nezměnil ({@see CheckFacts::earlierResults()};
 * zakladatel 24. 12. 2026: „Ano, i z dřívějšího tahu (Doporučeno)“, mění rozhodnutí z 1. 12. 2026), ve slovech řemeslníka
 * z rozhovoru, který tah dostal, ve znění karet, o kterých tah ví (i nahrazených, jako dřívější znění; #1717), nebo v
 * paměti Báry (zakladatel 1. 12. 2026: „Kód hlídá i částky z paměti“), když jí to řekl člověk; vlastní postřeh jen jako
 * domněnka (zakladatel 25. 12. 2026: „Ne jako fakt (Doporučeno)“, #2378). Zastaralý snímek v paměti nástrojů, záznam
 * bez verze ani dřívější odpovědi Báry oporou nejsou. Jestli věta částku nese, pozná kontrola, kód číslice
 * nečte (ADR 0041). Kontrola běží v tahu, který sečetl peníze ({@see TotalsCheck::summed()}), v tahu, který přečetl
 * záznam s penězi ({@see MeasuredReads}, #850: částku z faktury může zopakovat špatně), v tahu, který dostal vzpomínku
 * o penězích (stálou, vybavenou u výsledku nebo přečtenou nástrojem, #2378), a v tahu, jehož rozhovor nesl
 * blok paměti nástrojů ({@see ToolMemory}): tam může mít Bára částku, kterou si v tahu nepřečetla. Paměť
 * nástrojů i stálou paměť bere z obnoveného rozhovoru tahu, ne novým čtením: co si Bára v tahu zapsala nebo smazala,
 * na tom, co viděla, nic nemění. Rozhovor, který nejde obnovit, kontrolu spustí (raději kontrola navíc než bez ní).
 */
final readonly class TradesmanAnswerChannel implements OutgoingChannel
{
    public const string NAME = 'tradesman_answer';

    /** Kolik nálezů tah unese: nález a jeden další pokus, pak věta bez částky. */
    public const int MAX_FINDINGS = 2;

    /** Klíč podkladu, pod kterým režim předá vstupy tahu ({@see TurnInputs}); slova řemeslníka z nich složí až {@see evidence()}. */
    public const string INPUTS = 'inputs';

    /** Klíč podkladu s výsledky nástrojů z dřívějších tahů, které platí dodnes ({@see CheckFacts::earlierResults()}); bez nich chybí. */
    public const string EARLIER = 'earlier_results';

    /**
     * Výtka nálezu. Vrací jen jmenované částky, takže co zůstává a že o kontrole se nemluví, přidá jádro
     * ({@see Malformed::$namedOnly}, {@see ReturnedAnswer}).
     */
    private const string REBUKE = 'Než odpověď odešla, kontrola v ní našla částku bez opory ve výsledcích nástrojů z tohoto tahu, ve výsledcích z dřívějších tahů, které platí dodnes, ve slovech řemeslníka, ve znění karet, o kterých v rozhovoru víš, ani ve tvé stálé paměti: %s. Řemeslník zatím nic nedostal. Výsledek z dřívějšího tahu, jehož záznam se od té doby změnil nebo který už celý nemáš, oporu nedává: když částku umíš zjistit nástrojem, přečti si ji teď znovu a řiď se výsledkem. Součet řekni jen tak, jak je v phrase součtu, který sedí na jeho otázku. Částku z vlastního postřehu, kterou ti nikdo neřekl, smíš říct jen jako domněnku. Jinak částku vynech. Pak mu odpověď napiš znovu.';

    public function __construct(
        private TotalsCheck $totals,
        private AssistantPersonas $personas,
        private CheckFacts $facts,
        private TradesmanWords $words,
        private MeasuredReads $measuredReads,
        private OwnMessages $ownMessages,
        private Recollections $recollections,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return ConversationAnswerCheck::NAME;
    }

    /** Formální chybu odpověď v rozhovoru nemá; po vyčerpání se odpověď nahradí zálohou ({@see fallback()}). */
    public function limits(): Limits
    {
        return new Limits(self::MAX_FINDINGS, 1, '', endsTurn: true);
    }

    public function tally(): Tally
    {
        return new ReturnTally;
    }

    public function unsent(): string
    {
        return 'Odpověď neodešla';
    }

    public function replayed(): string
    {
        return 'Odpověď neodešla, napiš ji znovu.';
    }

    public function finding(string $listed): Malformed
    {
        return new Malformed(sprintf(self::REBUKE, $listed), namedOnly: true);
    }

    public function checks(RestoredTurn $restored, Draft $draft): bool
    {
        $prompt = $restored->prompt();

        // U starého tahu bez anotací nevíme, zda blok měl. Kontrolu proto také spustíme.
        $context = $prompt === null ? null : ContextAnnotations::from($prompt);

        if ($context === null || $context->toolMemory !== [] || $this->totals->summedIn($restored->steps())) {
            return true;
        }
        $read = $this->measuredReads->addresses($restored);

        return $this->measuredReads->money($read) || $this->moneyRemembered($restored, $context, $read);
    }

    /**
     * Nesl rozhovor tahu vzpomínku o penězích, stálou, vybavenou u výsledku nebo přečtenou nástrojem (adresa `memories/…`)?
     * Že je o penězích, řekla Bára při zápisu, text kód nečte.
     *
     * @param  list<RecordAddress>  $read  adresy záznamů z výsledků nástrojů tahu
     */
    private function moneyRemembered(RestoredTurn $restored, ContextAnnotations $context, array $read): bool
    {
        $memories = array_filter($read, fn (RecordAddress $address): bool => $address->kind === MemoriesRecordKind::NAME);
        $shown = array_values(array_unique([
            ...$context->standingMemory,
            ...array_merge([], ...array_column($restored->steps()->recalled(), 'memories')),
            ...array_column($memories, 'id'),
        ]));

        return $shown !== [] && CompanyContext::run($restored->turn->companyId, fn (): bool => $this->recollections->anyAboutMoney($shown));
    }

    /**
     * Text odpovědi, dnešek, výsledky čtecích nástrojů tahu ({@see CheckFacts::results()}), výsledky z dřívějších tahů,
     * které tah dostal v paměti nástrojů a platí dodnes ({@see EARLIER}, jen když nějaké jsou), co řemeslník napsal v tahu
     * i dřív v rozhovoru a karty, o kterých tah ví ({@see TradesmanWords}, ze vstupů od režimu), a stálá paměť Báry, jak ji tah dostal
     * (`standing_memory`, prázdná bez ní). Zprávy zákazníkům, které Bára v tahu sama napsala, jsou zvlášť jako fakt, ne
     * jako podklad ({@see OwnMessages}; bez nich klíč chybí).
     */
    public function evidence(RestoredTurn $restored, Draft $draft): array
    {
        $turn = $restored->turn;
        $inputs = $draft->basis[self::INPUTS] ?? null;
        $prompt = $restored->prompt();
        $earlier = $prompt === null ? [] : $this->facts->earlierResults($turn, $prompt);
        $own = $this->ownMessages->of($restored);

        return [
            'text' => $draft->text,
            'today' => CompanyContext::run($turn->companyId, fn (): string => TurnClock::now()->format('Y-m-d')),
            'results' => $this->facts->results($restored),
            ...($earlier === [] ? [] : [self::EARLIER => $earlier]),
            ...($inputs instanceof TurnInputs ? $this->words->of($turn, $inputs) : ['tradesman_said' => [], 'tradesman_earlier' => []]),
            'standing_memory' => $prompt === null ? '' : TurnContext::standingMemoryOf($prompt),
            ...($own === [] ? [] : [OwnMessages::KEY => $own]),
        ];
    }

    /** Věta bez částky, složená kódem, když ani další pokus kontrolou neprošel. */
    public function fallback(AssistantTurn $turn, Draft $draft): string
    {
        $persona = CompanyContext::run($turn->companyId, fn () => $this->personas->of($turn->companyId));

        return $persona->tradesmanAddress->pick('Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.', 'Tu částku vám teď s jistotou neřeknu, zkuste se zeptat jinak.');
    }
}
