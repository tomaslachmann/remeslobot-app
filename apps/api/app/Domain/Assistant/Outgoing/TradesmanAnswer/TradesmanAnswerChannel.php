<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\ReturnTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď řemeslníkovi v rozhovoru (#923, #1717): text na konci tahu, ne volání nástroje. Pokusy jsou vrácené
 * odpovědi tahu ({@see ReturnTally}): nález a jeden další pokus ({@see TurnFinish::retry()}), pak řemeslník dostane
 * větu bez částky. Kontrola částek běží v tahu, který sečetl peníze ({@see TotalsCheck::summed()}).
 */
final readonly class TradesmanAnswerChannel implements OutgoingChannel
{
    public const string NAME = 'tradesman_answer';

    /** Kolik nálezů tah unese: nález a jeden další pokus, pak věta bez částky. */
    public const int MAX_FINDINGS = 2;

    private const string REBUKE = 'Než odpověď odešla, kontrola v ní našla částku bez opory v součtech z get_total: %s. Řemeslník zatím nic nedostal. Napiš mu odpověď znovu: částku řekni jen tak, jak je v phrase součtu, který sedí na jeho otázku, nebo ji vynech.';

    public function __construct(private TotalsCheck $totals, private AssistantPersonas $personas) {}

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
        return $this->totals->summed($turn);
    }

    /** Text odpovědi, dnešek a součty tahu za vlastníka rozhovoru. */
    public function evidence(AssistantTurn $turn, Draft $draft): array
    {
        return $this->totals->basis($turn, Actor::assistantFor($turn->companyId, ConversationOwner::of($turn)), $draft->text);
    }

    /** Věta bez částky, složená kódem, když ani další pokus kontrolou neprošel. */
    public function fallback(AssistantTurn $turn, Draft $draft): string
    {
        $persona = CompanyContext::run($turn->companyId, fn () => $this->personas->of($turn->companyId));

        return $persona->tradesmanAddress->pick('Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.', 'Tu částku vám teď s jistotou neřeknu, zkuste se zeptat jinak.');
    }
}
