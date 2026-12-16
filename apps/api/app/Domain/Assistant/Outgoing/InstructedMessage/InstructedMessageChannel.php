<?php

namespace App\Domain\Assistant\Outgoing\InstructedMessage;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\StepTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;

/**
 * Vlastní zpráva zákazníkovi z rozhovoru s řemeslníkem (`write_customer` v tahu řemeslníka, #1997): stejná kontrola
 * zahajované zprávy a stejné pokusy jako u Hlídače, jen cesta po neúspěchu je karta se zněním (`draft_customer_message`),
 * protože s řemeslníkem Bára právě mluví. Tah chybou nekončí. Zálohu kanál nemá.
 *
 * TODO(#1997): slova řemeslníka jako opora kontroly (díl 2c); do té doby vzkaz s údajem od něj kontrola nepustí.
 */
final readonly class InstructedMessageChannel implements OutgoingChannel
{
    public const string NAME = 'instructed_message';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string INSTEAD = 'Když ten údaj umíš zjistit nástrojem, přečti si ho teď znovu a zprávu přepiš; jinak ji připrav na kartu se zněním (draft_customer_message), ať ji řemeslník schválí.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Když to má zákazník dostat, připrav to na kartu se zněním (draft_customer_message), nebo řemeslníkovi řekni, že to neodešlo.';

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
        return new Limits(WriteCustomerTool::MAX_FAILED_CALLS, WriteCustomerTool::MAX_FAILED_CALLS, self::NO_ATTEMPTS, endsTurn: false);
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
        $reason = (string) OutgoingText::reread(WriteCustomerTool::UNSENT, $listed)->reason;

        return new Malformed("{$reason} ".self::INSTEAD, $reason);
    }

    public function replayed(): string
    {
        return OutgoingText::rewrite(WriteCustomerTool::UNSENT);
    }

    public function checks(AssistantTurn $turn, Draft $draft): bool
    {
        return true;
    }

    /** Podklady připravila cesta textu zákazníkovi (`CheckedText`) i s tématem, které Bára u zprávy označila. */
    public function evidence(AssistantTurn $turn, Draft $draft): array
    {
        return $draft->basis;
    }

    public function fallback(AssistantTurn $turn, Draft $draft): null
    {
        return null;
    }
}
