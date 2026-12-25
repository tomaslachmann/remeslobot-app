<?php

namespace App\Domain\Assistant\Outgoing\CustomerReply;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\StepTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;

/**
 * Odpověď zákazníkovi v rozhovoru (`reply_customer`, návrh §2.2, #854): kontrola vždy, nález a jeden další pokus
 * ({@see ReplyCustomerTool::MAX_FINDINGS}), formální neúspěchy zvlášť ({@see ReplyCustomerTool::MAX_FAILED_CALLS},
 * #1716). Pokusy počítají i neúspěšné návrhy karty (ten nástroj taky skládá). Když dojdou, tah končí a zákazníkovi
 * jde záloha z režimu (`NoCustomerReply`), ne text kanálu.
 */
final readonly class CustomerReplyChannel implements OutgoingChannel
{
    public const string NAME = 'customer_reply';

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return CustomerReplyCheck::NAME;
    }

    public function limits(): Limits
    {
        return new Limits(ReplyCustomerTool::MAX_FINDINGS, ReplyCustomerTool::MAX_FAILED_CALLS, ReplyCustomerTool::NO_ATTEMPTS, endsTurn: true);
    }

    public function tally(): Tally
    {
        return new StepTally(ReplyCustomerTool::NAME);
    }

    public function unsent(): string
    {
        return ReplyCustomerTool::UNSENT;
    }

    public function finding(string $listed): Malformed
    {
        return OutgoingText::reread(ReplyCustomerTool::UNSENT, $listed);
    }

    public function replayed(): string
    {
        return OutgoingText::rewrite(ReplyCustomerTool::UNSENT);
    }

    public function checks(RestoredTurn $restored, Draft $draft): bool
    {
        return true;
    }

    /** Podklady připravila cesta textu zákazníkovi (`CheckedText`). */
    public function evidence(RestoredTurn $restored, Draft $draft): array
    {
        return $draft->basis;
    }

    public function fallback(AssistantTurn $turn, Draft $draft): null
    {
        return null;
    }
}
