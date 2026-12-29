<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Limits\AssistantNeverConfirms\AssistantNeverConfirms;
use App\Domain\Appointments\Proposer;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;

/**
 * Zákazník v rozhovoru řekl ano času, který mu řemeslník sám schválil, a parťák termín za stranu zákazníka potvrdí
 * (#1083, zakladatel 15. 11. 2026: „Odpovědí v rozhovoru (Recommended)“). Je to totéž potvrzení jako
 * {@see ConfirmAppointment} přes odkaz, jen ho za zákazníka předá parťák: stejný přechod automatu a stejný průchod
 * do domluveného ({@see AppointmentStates::acceptOffer()}, úzká výjimka z {@see AssistantNeverConfirms}).
 *
 * Vlastní typ akce kvůli třídě rizika (ADR 0041, statická na typu): potvrzení termínu je pro parťáka „na potvrzení,
 * dokud řemeslník oblast nepovolí“, tady ale řemeslník už rozhodl, když čas sám schválil. Proto
 * {@see RequestUntilGranted}: v rozhovoru se zákazníkem se provede rovnou, s povolením oblasti proveď a oznam.
 * Verze je povinná: potvrdí se jen termín ve verzi, ve které volající ověřil čas, ke kterému zákazník řekl ano;
 * termín, který se mezitím změnil, skončí konfliktem. Srážku s jiným čekajícím
 * termínem parťák nerozhodne ani tady ({@see CollisionGuard}); zákazník přes odkaz ano, jako u potvrzení.
 *
 * Čas nabídky si mezitím může podržet odkazem jiný zákazník. Podle jediné definice (`CollisionGuard::collision()`,
 * #1325 S1) to srážka není, protože o nabídce rozhodl řemeslník sám, a karta řešení proto nevzniká (#352, D4,
 * místo 3). Potvrzení tu skončí `collides_with_hold`, nástroj `confirm_offered_time` pošle tah na `ask_tradesman`
 * a o podržení se řemeslník dozví z podnětu podržení zákazníka (#231).
 *
 * Patří do oblasti termínů ({@see InAppointmentsArea}, výklad orchestrátora podle zakladatele 5. 12. 2026: „bara ma
 * podrzet termin a potvrdit sama“, „kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“; potvrdí zakladatel
 * v PR #1969): s platnou dohodou o termínech potvrdí parťák na „ano“ i čas, který vybral sám
 * ({@see Proposer::confirmableForCustomerBy()}). Čas, který řemeslník sám schválil, potvrdí i bez dohody a po jejím
 * odvolání: třída rizika ho bez povolení provede rovnou (ne kartou) a akce ho podle původu pustí (#1083).
 */
final readonly class AcceptOfferedTime implements ConcernsCustomer, ExpectsVersion, HasTargets, InAppointmentsArea, RequestUntilGranted
{
    /** Čas termínu neschválil řemeslník, nebo za zákazníka nejedná strana zákazníka ({@see AppointmentStates::acceptOffer()}). */
    public const string NOT_OFFERED = 'not_offered_by_tradesman';

    public function __construct(
        public string $appointmentId,
        public int $expectedVersion,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** Termín jen mění stav ve firmě; zprávu o něm zákazníkovi posílá jiný úkon. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky, ke které termín patří; čte ji ze záznamu termínu. */
    public function targets(): array
    {
        return [new Target(Job::ref(AppointmentJob::ofAppointment($this->appointmentId)), Relation::Subject)];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);
        $result = AppointmentStates::acceptOffer($context, $appointment);
        app(CollisionGuard::class)->require($party, $appointment);

        return $result;
    }
}
