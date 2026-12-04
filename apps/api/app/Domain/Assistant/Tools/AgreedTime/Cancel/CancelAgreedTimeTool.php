<?php

namespace App\Domain\Assistant\Tools\AgreedTime\Cancel;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelForCustomer;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AgreedTime\AgreedTimeOfTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ReachDetails;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Closure;
use LogicException;

/**
 * Zákazník v rozhovoru ruší svůj domluvený termín („ruším to“): `cancel_agreed_time(starts_at, job_id)` (#1605, zakladatel
 * 25. 11. 2026: „Vyřídí sama (Doporučeno)“, zrušení provede). Že ruší a který termín myslí, posoudí model (ADR 0041); termín
 * najde {@see AgreedTimeOfTurn} jen mezi domluvenými termíny zákazníka místnosti a zruší ho akce {@see CancelForCustomer}
 * ve verzi, kterou nástroj ověřil, stejným přechodem jako zákazník přes odkaz (`CancelStep`). Čekající přesun termínu se
 * uvolní s ním. Zakázku cizího zákazníka v `job_id` odmítne brána (`OTHER_CUSTOMER`, {@see JobPerson}).
 *
 * Řemeslník dostane jedinou větu {@see TurnNotice} nad termínem, se stejným textem jako po zrušení přes odkaz
 * ({@see AppointmentCancelled::noticeText()}): krok parťáka ve složce větu o změně od zákazníka nemá, takže druhou nedá
 * myšlení (#231), a s povolením oblasti ji „proveď a oznam“ vezme pod týmž klíčem. Kartu poptávky zakázce zrušeného
 * termínu konec téhož tahu nezaloží (`WithdrawnInTurn`). Kontrola odpovědi dostane podklad {@see self::REACHED} s časem
 * zrušeného termínu. Obnovené volání vezme hotové zrušení ({@see Actions::completed()}).
 *
 * Schéma není strict: strict schémata režimu customer jsou na stropu velikosti gramatiky (`SchemaBudget::MAX_SCHEMA_SIZE`)
 * a zvýšit ho jde jen po živém volání (#104). Vstup ověří nástroj sám ({@see AgreedTimeOfTurn}, `IsoTimeRange`).
 */
final readonly class CancelAgreedTimeTool implements ReachDetails
{
    public const string NAME = 'cancel_agreed_time';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745): domluvený termín se na přání zákazníka zrušil a řemeslník dostal větu. */
    public const string REACHED = 'agreed_time_cancelled';

    public const string DESCRIPTION = 'Zavolej, když zákazník jasně zrušil svůj domluvený termín (třeba „ruším to“, „nepřijeďte“). '
        .'Termín zrušíš a řemeslník dostane zprávu. Když zákazník jen váhá, nebo chce termín jen přesunout, nevolej ho; přesun je move_agreed_time. '
        .'Žádost, která ještě čeká na řemeslníka, tím nezrušíš (to je withdraw_held_time).';

    public const string CANCELLED = 'Domluvený termín je zrušený a řemeslník dostal zprávu, že ho zákazník zrušil. '
        .'Napiš zákazníkovi svými slovy, že je termín zrušený. Řemeslníka se na to neptej a neslibuj, že se ozve.';

    public function __construct(private Actions $actions, private TurnNotice $notice, private AgreedTimeOfTurn $agreed) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object([
            'starts_at' => ['type' => 'string', 'description' => AgreedTimeOfTurn::STARTS_AT],
            'job_id' => ['type' => ['string', 'null'], 'description' => AgreedTimeOfTurn::JOB_ID],
        ]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return CancelForCustomer::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    /** Čas zrušeného termínu pro kontrolu odpovědi: den a hodina, o kterých Bára smí říct, že jsou zrušené. */
    public function reachDetails(string $event, AssistantTurn $turn, Closure $results): array
    {
        if ($event !== self::REACHED) {
            return [];
        }
        foreach (array_reverse($results()) as $result) {
            $id = $result->data['appointment_id'] ?? null;
            $facts = is_string($id) ? CompanyContext::run($turn->companyId, fn () => Appointment::query()->find($id)?->facts(Company::current()->timezone)) : null;
            if ($facts !== null) {
                return ['parts' => $facts['parts']];
            }
        }

        return [];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $done = $this->actions->completed($run->actor(), CancelForCustomer::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->cancelled($call, $run, $done);
        }
        $appointment = $this->agreed->of($call, $run->turn);
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $result = $this->actions->run($run->actor(), new CancelForCustomer($appointment->id, $appointment->version), $run->idempotencyKey);

        return $result->ok() ? $this->cancelled($call, $run, $result) : ToolOutcome::fromAction($result, "Nic se nezrušilo: {$result->reason}");
    }

    /** Zrušené (i obnovené) volání: jedna věta řemeslníkovi nad termínem pod klíčem volání a fakta pro model. */
    private function cancelled(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Zrušení termínu nevrátilo jeho ID.');
        }
        $text = (new AppointmentCancelled)->noticeText(['reason' => EndReason::Cancelled->value], null) ?? throw new LogicException('Zrušený termín nemá větu pro řemeslníka.');
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o zrušeném termínu', new SubjectRef(AppointmentSubject::NAME, $id));
        $facts = json_encode(['appointment_id' => $id, 'state' => $result->data['state'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new ToolOutcome(self::CANCELLED."\n".$facts, false, $result->invocationId, $proposalId, $text, reachedTradesman: self::REACHED);
    }
}
