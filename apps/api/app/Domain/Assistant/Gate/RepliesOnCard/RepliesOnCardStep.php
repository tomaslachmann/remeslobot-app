<?php

namespace App\Domain\Assistant\Gate\RepliesOnCard;

use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentCustomerStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\ReplyAgreements;
use App\Support\Tenancy\CompanyContext;

/**
 * Krok brány podle dohody o odpovědích zákazníkům ({@see ReplyAgreements}, #1446): když ji řemeslník chce nejdřív vidět,
 * jde odpověď `reply_customer` jako návrh, stejně jako v „mluvím jen já“ ({@see SilentCustomerStep}). Vznikne karta
 * `customer_reply`, kterou jde schválit i větou (ADR 0049), a zákazník mezitím dostane „ověřím to a ozvu se“
 * ({@see CustomerDelivery}). Dohoda, podle které odpověď odchází rovnou, nic nepovoluje: krok ji pustí bez názoru
 * a rozhodnou ostatní. Ostatní nástroje zákazníkovi volnou odpověď nepíšou.
 */
final readonly class RepliesOnCardStep implements GateStep
{
    public function __construct(private ReplyAgreements $agreements) {}

    public function name(): string
    {
        return 'replies_on_card';
    }

    public function decide(GateCall $call): StepVerdict
    {
        if (! $call->tool() instanceof ReplyCustomerTool) {
            return StepVerdict::pass();
        }
        $turn = $call->turn;

        return CompanyContext::run($turn->companyId, fn (): bool => $this->agreements->shownFirst(RoomCustomer::person($turn->subjectId)) !== null)
            ? StepVerdict::of(RiskDecision::propose(self::class))
            : StepVerdict::pass();
    }
}
