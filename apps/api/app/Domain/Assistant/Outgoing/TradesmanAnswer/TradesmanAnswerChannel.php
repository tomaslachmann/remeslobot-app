<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\ReturnTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď řemeslníkovi v rozhovoru (#923, #1717): text na konci tahu, ne volání nástroje. Pokusy jsou vrácené
 * odpovědi tahu ({@see ReturnTally}): nález a jeden další pokus ({@see TurnFinish::retry()}), pak řemeslník dostane
 * větu bez částky.
 *
 * Částka peněz v odpovědi musí mít oporu ve výsledku nástroje z téhož tahu, nebo ji řekl řemeslník sám (zakladatel
 * 1. 12. 2026: „Kód hlídá i částky z paměti“). Jestli věta částku nese, pozná kontrola, kód číslice nečte (ADR 0041).
 * Kontrola běží v tahu, který sečetl peníze ({@see TotalsCheck::summed()}), a v tahu, kterému se přehrála paměť
 * nástrojů ({@see ToolMemory}): jen tam může mít Bára částku, kterou si v tahu nepřečetla.
 */
final readonly class TradesmanAnswerChannel implements OutgoingChannel
{
    public const string NAME = 'tradesman_answer';

    /** Kolik nálezů tah unese: nález a jeden další pokus, pak věta bez částky. */
    public const int MAX_FINDINGS = 2;

    private const string REBUKE = 'Než odpověď odešla, kontrola v ní našla částku bez opory ve výsledcích nástrojů z tohoto tahu: %s. Řemeslník zatím nic nedostal. Paměť z dřívějších tahů oporu nedává: když částku umíš zjistit nástrojem, přečti si ji teď znovu a řiď se výsledkem. Součet řekni jen tak, jak je v phrase součtu, který sedí na jeho otázku. Jinak částku vynech. Pak mu odpověď napiš znovu.';

    public function __construct(private TotalsCheck $totals, private AssistantPersonas $personas, private ToolMemory $memory, private CheckFacts $facts) {}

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
        return new Malformed(sprintf(self::REBUKE, $listed));
    }

    public function checks(AssistantTurn $turn, Draft $draft): bool
    {
        return $this->totals->summed($turn)
            || CompanyContext::run($turn->companyId, fn (): ?string => $this->memory->for($turn, app(TurnModes::class)->of($turn->mode))) !== null;
    }

    /**
     * Text odpovědi, dnešek, výsledky nástrojů tahu ({@see CheckFacts::results()}) a co řemeslník v tahu napsal
     * (`tradesman_said`, složil režim ze vstupů tahu).
     */
    public function evidence(AssistantTurn $turn, Draft $draft): array
    {
        return [
            'text' => $draft->text,
            'today' => CompanyContext::run($turn->companyId, fn (): string => TurnClock::now()->format('Y-m-d')),
            'results' => $this->facts->results($turn),
            'tradesman_said' => $draft->basis['tradesman_said'] ?? [],
        ];
    }

    /** Věta bez částky, složená kódem, když ani další pokus kontrolou neprošel. */
    public function fallback(AssistantTurn $turn, Draft $draft): string
    {
        $persona = CompanyContext::run($turn->companyId, fn () => $this->personas->of($turn->companyId));

        return $persona->tradesmanAddress->pick('Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.', 'Tu částku vám teď s jistotou neřeknu, zkuste se zeptat jinak.');
    }
}
