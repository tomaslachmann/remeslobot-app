<?php

namespace App\Domain\Assistant\Gate\SilentCustomer;

use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\People\ReplyMode;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Krok brány podle režimu „mluvím jen já“ ({@see ReplyMode::Silent}, invariant návrhu §1.3, ADR 0041, #1071):
 * v místnosti zákazníka, se kterým mluví jen řemeslník, jde odpověď `reply_customer` řemeslníkovi jako návrh.
 * Rozhodnutí je „navrhni“ bez povolení oblasti, takže povolení ani tvrzení bez ceny odpověď nepustí: nástroj
 * ji složí a zkontroluje jako u karty s cenou ({@see ReplyCustomerTool::defer()}, #630), vznikne karta
 * s příkazem `customer_reply` a zákazník mezitím dostane šablonu předání ({@see CustomerDelivery}). Samotné
 * předání (jen tvrzení `handoff`) kartu nezakládá, nástroj ho vyřídí jako jinde (#1069).
 *
 * Ostatní nástroje krok pustí bez názoru: zákazníkovi nic nepíšou, kromě šablony z myšlení (`send_customer_template`,
 * #227), která režim hlídá sama: nástroj ji odmítne a zpráva jde jako zahajovaná, takže ji režim zastaví i po
 * zařazení. Místnost bez člověka v režimu není a sem nepatří: jestli má kudy odepsat, hlídá nástroj (#478,
 * {@see ReplyCustomerTool}).
 */
final readonly class SilentCustomerStep implements GateStep
{
    public function name(): string
    {
        return 'silent_customer';
    }

    public function decide(GateCall $call): StepVerdict
    {
        if (! $call->tool() instanceof ReplyCustomerTool) {
            return StepVerdict::pass();
        }
        $turn = $call->turn;

        return CompanyContext::run($turn->companyId, fn (): bool => RoomCustomer::silent($turn->subjectId))
            ? StepVerdict::of(RiskDecision::propose(self::class))
            : StepVerdict::pass();
    }
}
