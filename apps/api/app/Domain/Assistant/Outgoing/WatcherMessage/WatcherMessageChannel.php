<?php

namespace App\Domain\Assistant\Outgoing\WatcherMessage;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\StepTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;

/**
 * Vlastní zpráva zákazníkovi z myšlení Hlídače (`write_customer`, #1281 A2): kontrola zahajované zprávy vždy, nález
 * a jeden další pokus, formální neúspěch zvlášť se stejným stropem ({@see WriteCustomerTool::MAX_FAILED_CALLS}, #1716).
 * Když pokusy dojdou, tah nekončí: Bára se může zeptat řemeslníka. Zálohu kanál nemá.
 */
final readonly class WatcherMessageChannel implements OutgoingChannel
{
    public const string NAME = 'watcher_message';

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return InitiatedMessageCheck::NAME;
    }

    public function limits(): Limits
    {
        return new Limits(WriteCustomerTool::MAX_FAILED_CALLS, WriteCustomerTool::MAX_FAILED_CALLS, WriteCustomerTool::NO_ATTEMPTS, endsTurn: false);
    }

    public function tally(): Tally
    {
        return new StepTally(WriteCustomerTool::NAME);
    }

    public function unsent(): string
    {
        return WriteCustomerTool::UNSENT;
    }

    public function finding(string $listed): Malformed
    {
        return OutgoingText::reread(WriteCustomerTool::UNSENT, $listed);
    }

    public function replayed(): string
    {
        return OutgoingText::rewrite(WriteCustomerTool::UNSENT);
    }

    public function checks(RestoredTurn $restored, Draft $draft): bool
    {
        return true;
    }

    /** Podklady připravila cesta textu zákazníkovi (`CheckedText`) i s tématem, které Bára u zprávy označila (#260). */
    public function evidence(RestoredTurn $restored, Draft $draft): array
    {
        return $draft->basis;
    }

    public function fallback(AssistantTurn $turn, Draft $draft): null
    {
        return null;
    }
}
