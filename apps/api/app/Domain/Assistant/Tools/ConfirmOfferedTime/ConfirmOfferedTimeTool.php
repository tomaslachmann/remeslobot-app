<?php

namespace App\Domain\Assistant\Tools\ConfirmOfferedTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Zákazník přijme nabídnutý čas odpovědí v rozhovoru `confirm_offered_time(starts_at)` (#1083, zakladatel 15. 11. 2026:
 * „Odpovědí v rozhovoru (Recommended)“: „Na jasné ‚ano‘ zákazníka Bára termín potvrdí. Smí to jen u času, který
 * řemeslník sám schválil. Řemeslník dostane zprávu, že je domluveno.“). Jestli zákazník souhlasí, posoudí model
 * (ADR 0041). Kód hlídá hranici: termín zákazníka místnosti tahu ve firmě tahu, který čeká na zákazníka, začíná
 * v `starts_at` (čas, ke kterému zákazník řekl ano) a jehož čas navrhl řemeslník; potvrdí ho akce
 * {@see AcceptOfferedTime} ve verzi, kterou nástroj ověřil. Podržení čekající na řemeslníka ani čas, který řemeslník
 * neschválil, nepotvrdí. Zákazníka ani místnost argument neurčuje.
 *
 * Řemeslník dostane zprávu {@see TurnNotice} se stejným textem jako po potvrzení zákazníkem přes odkaz
 * ({@see AppointmentAgreed::noticeText()}); s povolením oblasti ji „proveď a oznam“ vezme pod týmž klíčem, druhá nevznikne.
 * Obnovené volání vezme hotové potvrzení ({@see Actions::completed()}): kontrola před akcí by na domluvený termín
 * už nenarazila. Jen režim zákazník (#707, `ToolModeSidesTest`); navazující tah zápis odmítne.
 *
 * TODO(#746): eval sada neumí výchozí stav s časem, který čeká na zákazníka (`fixtures.appointments` zakládá jen
 * domluvené termíny); chybí případ „zákazník řekne ano nabídnutému času“ i „zákazník váhá“.
 */
final readonly class ConfirmOfferedTimeTool implements TurnTool
{
    public const string NAME = 'confirm_offered_time';

    private const string DESCRIPTION = 'Zavolej, když zákazník jasně řekl ano času, který mu řemeslník nabídl a který teď čeká na zákazníka (třeba čas, který jsi mu nabídla po potvrzení řemeslníka). '
        .'Termín za zákazníka potvrdíš, je pak domluvený a řemeslník dostane zprávu. '
        .'Když zákazník váhá, ptá se, chce jiný čas, nebo souhlas není jasný, nevolej ho. Podržení, které čeká na řemeslníka, tím nepotvrdíš.';

    private const string STARTS_AT = 'Začátek nabídnutého času, ke kterému zákazník řekl ano, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00.';

    public const string AGREED = 'Termín je domluvený a řemeslník dostal zprávu. Řekni to zákazníkovi; čas mu řekni tvrzením appointment s appointment_id.';

    public const string NOT_OFFERED = 'S tímhle začátkem na zákazníka nečeká žádný čas, který mu řemeslník sám nabídl. Nic se nepotvrdilo. '
        .'Termín, který čeká na řemeslníka, ani čas, který řemeslník neschválil, za zákazníka nepotvrdíš: řekni zákazníkovi, že to ověříš, a zeptej se řemeslníka přes ask_tradesman.';

    public const string INVALID_TIME = 'starts_at potřebuje čas v ISO 8601 s posunem. Nic se nepotvrdilo; oprav ho a zavolej nástroj znovu.';

    public function __construct(private Actions $actions, private TurnNotice $notice) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object(['starts_at' => ['type' => 'string', 'description' => self::STARTS_AT]]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return AcceptOfferedTime::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $done = $this->actions->completed($run->actor(), AcceptOfferedTime::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->agreed($call, $run, $done);
        }
        $start = IsoTimeRange::instant($call->input['starts_at'] ?? null);
        if ($start === null) {
            return ToolOutcome::error(self::INVALID_TIME);
        }
        $offer = CompanyContext::run($run->turn->companyId, fn () => $this->offer($run->turn, $start));
        if ($offer === null) {
            return ToolOutcome::error(self::NOT_OFFERED);
        }
        $result = $this->actions->run($run->actor(), new AcceptOfferedTime($offer->id, $offer->version), $run->idempotencyKey);
        if ($result->ok()) {
            return $this->agreed($call, $run, $result);
        }

        return ToolOutcome::fromAction($result, $result->rejectionCode('') === AcceptOfferedTime::NOT_OFFERED
            ? self::NOT_OFFERED
            : "Nic se nepotvrdilo: {$result->reason} Řekni zákazníkovi, že to ověříš, a zeptej se řemeslníka přes ask_tradesman.");
    }

    /**
     * Jediný termín zákazníka místnosti, který čeká na zákazníka a začíná v `$start`, nebo `null`. Kdo čas navrhl,
     * ověří akce pod zámkem. Čte ve firmě tahu.
     */
    private function offer(AssistantTurn $turn, CarbonImmutable $start): ?Appointment
    {
        $customerId = RoomCustomer::of($turn->subjectId);
        if ($customerId === null) {
            return null;
        }
        $offers = Appointment::query()
            ->where('state', AppointmentState::AwaitingCustomer->value)
            ->whereIn('job_id', Job::query()->where('customer_person_id', $customerId)->select('id'))
            ->get()
            ->filter(fn (Appointment $appointment) => $appointment->startsAt()->equalTo($start));

        return $offers->count() === 1 ? $offers->first() : null;
    }

    /** Potvrzené (i obnovené) volání: zpráva řemeslníkovi pod klíčem volání a fakta pro model. */
    private function agreed(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Potvrzení termínu nevrátilo jeho ID.');
        }
        $text = CompanyContext::run($run->turn->companyId, fn () => (new AppointmentAgreed)->noticeText([], app(NoticedAppointments::class)->of($id)));
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o domluveném termínu');
        $facts = json_encode(['appointment_id' => $id, 'state' => $result->data['state'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new ToolOutcome(self::AGREED."\n".$facts, false, $result->invocationId, $proposalId, $text);
    }
}
