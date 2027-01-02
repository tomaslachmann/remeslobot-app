<?php

namespace App\Domain\Assistant\Tools\ConfirmOfferedTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\CustomerAppointments;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HasCallTargets;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Informing\About;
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
 * v `starts_at` (čas, ke kterému zákazník řekl ano) a jehož čas navrhl řemeslník, nebo s platnou dohodou o termínech
 * vybrala Bára (#1615); potvrdí ho akce {@see AcceptOfferedTime} ve verzi, kterou nástroj ověřil. Podržení čekající na
 * řemeslníka ani čas, který řemeslník neschválil, bez dohody nepotvrdí. Zákazníka ani místnost argument neurčuje.
 *
 * Řemeslník dostane zprávu {@see TurnNotice} se stejným textem jako po potvrzení zákazníkem přes odkaz
 * ({@see AppointmentAgreed::noticeText()}); s povolením oblasti ji „proveď a oznam“ vezme pod týmž klíčem, druhá nevznikne.
 * Zákazníkovi Bára napíše svými slovy, že je domluveno a na kdy, s časem v tvrzení {@see AcceptedTimeClaim}: to má
 * oporu jen v termínu domluveném tímhle nástrojem v tomtéž tahu a odejde bez karty (zakladatel 15. 11. 2026: „Bára
 * svými slovy (Recommended)“).
 * Obnovené volání vezme hotové potvrzení ({@see Actions::completed()}): kontrola před akcí by na domluvený termín
 * už nenarazila. Jen režim zákazník (#707, `ToolModeSidesTest`); navazující tah zápis odmítne.
 *
 * TODO(#746): eval sada neumí výchozí stav s časem, který čeká na zákazníka (`fixtures.appointments` zakládá jen
 * domluvené termíny); chybí případ „zákazník řekne ano nabídnutému času“ i „zákazník váhá“.
 */
final readonly class ConfirmOfferedTimeTool implements HasCallTargets, TurnTool
{
    public const string NAME = 'confirm_offered_time';

    private const string DESCRIPTION = 'Zavolej, když zákazník jasně řekl ano času, který teď čeká na zákazníka: času, který mu nabídl řemeslník (třeba čas, který jsi mu nabídla po potvrzení řemeslníka), nebo času, který jsi mu sama nabídla, když ti to dohoda o termínech dovoluje. '
        .'Časy, které teď čekají na zákazníka, máš v místnosti v `offered_times`; jako starts_at dej starts_at první části toho, ke kterému řekl ano. '
        .'Termín za zákazníka potvrdíš, je pak domluvený a řemeslník dostane zprávu. '
        .'Když zákazník váhá, ptá se, chce jiný čas, nebo souhlas není jasný, nevolej ho. Podržení, které čeká na řemeslníka, tím nepotvrdíš.';

    private const string STARTS_AT = 'Začátek nabídnutého času, ke kterému zákazník řekl ano, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00.';

    /** `%s` doplní {@see TurnNotice::saying()} podle toho, jestli řemeslník zprávu dostal. */
    public const string AGREED = 'Termín je domluvený%s. Napiš zákazníkovi svými slovy, že je domluveno a na kdy; čas mu řekni tvrzením accepted_time a do jeho pole id dej hodnotu appointment_id z výsledku.';

    public const string AGREED_IN_TURN = 'Tenhle termín jsi v tomto tahu už potvrdila (appointment_id %s). Nic dalšího nepotvrzuj ani se řemeslníka neptej. '
        .'Jestli jsi to zákazníkovi ještě nenapsala, napiš mu svými slovy, že je domluveno a na kdy; čas mu řekni tvrzením accepted_time a do jeho pole id dej uvedenou hodnotu appointment_id.';

    public const string ALREADY_AGREED = 'Tenhle čas je termín zákazníka (appointment_id %s), který už byl domluvený dřív. Nic dalšího nepotvrzuj ani se řemeslníka neptej. '
        .'Zákazník už ví, že je domluveno a na kdy: čas znovu neříkej a odpověz jen na to, co ještě chce. Když se na čas sám ptá, řekni mu ho tvrzením appointment a do jeho pole id dej uvedenou hodnotu appointment_id.';

    public const string NOT_OFFERED = 'S tímhle začátkem na zákazníka nečeká žádný čas, který mu řemeslník sám nabídl. Nic se nepotvrdilo. '
        .'Termín, který čeká na řemeslníka, ani čas, který řemeslník neschválil, za zákazníka nepotvrdíš. '
        .'Když zákazník chce konkrétní čas, který jde podržet, podrž ho: novou návštěvu nástrojem create_appointment, jiný čas návštěvy, kterou už má, nástrojem change_appointment_time. Řemeslník dostane jedinou kartu s termínem a na tentýž čas se ho přes ask_tradesman neptej. '
        .'Přes ask_tradesman se ptej jen na to, co karta termínu nepokrývá, a když podržet nejde.';

    public const string INVALID_TIME = 'starts_at potřebuje čas v ISO 8601 s posunem. Nic se nepotvrdilo; oprav ho a zavolej nástroj znovu.';

    public function __construct(private Actions $actions, private TurnNotice $notice, private CustomerAppointments $appointments, private AcceptedTimeClaim $acceptedTime) {}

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

    /** Potvrzení jen mění stav ve firmě, jako jeho akce. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Zakázku říká záznam termínu, který v ten čas na zákazníka čeká (u obnoveného volání už domluveného); jinak se neví. */
    public function callTargets(ToolCall $call, AssistantTurn $turn): array
    {
        $start = IsoTimeRange::instant($call->input['starts_at'] ?? null);
        $appointment = $start === null ? null : $this->appointments->startingAt($turn, $start, AppointmentState::AwaitingCustomer)
            ?? $this->appointments->startingAt($turn, $start, AppointmentState::Agreed);

        return $appointment === null ? CallTargets::concerning($this->person($call, $turn))->targets : [new Target(Job::ref($appointment->job_id), Relation::Subject)];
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
        $offer = $this->appointments->startingAt($run->turn, $start, AppointmentState::AwaitingCustomer);
        if ($offer === null) {
            return $this->notOffered($run->turn, $start);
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
     * Na začátek `$start` nečeká žádná nabídka. Když v něm začíná termín zákazníka, který už je domluvený (druhé
     * „ano“, review #1089 L1), Bára se to dozví a řemeslníka se neptá: termín, který domluvila v tomto tahu, říká tvrzení
     * `accepted_time`, dřívější domluvu zákazník zná (review #1089, kolo 2 L3). Všechno je výsledek s chybou: nic se
     * neprovedlo a s povolením oblasti by „proveď a oznam“ řemeslníkovi hlásil potvrzení, které nenastalo.
     */
    private function notOffered(AssistantTurn $turn, CarbonImmutable $start): ToolOutcome
    {
        $agreed = $this->appointments->startingAt($turn, $start, AppointmentState::Agreed);
        if ($agreed === null) {
            return ToolOutcome::error(self::NOT_OFFERED);
        }
        $inTurn = CompanyContext::run($turn->companyId, fn (): bool => $this->acceptedTime->happenedIn(['appointment_id' => $agreed->id], $turn));

        return ToolOutcome::error(sprintf($inTurn ? self::AGREED_IN_TURN : self::ALREADY_AGREED, $agreed->id));
    }

    /** Potvrzené (i obnovené) volání: zpráva řemeslníkovi pod klíčem volání a fakta pro model. */
    private function agreed(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Potvrzení termínu nevrátilo jeho ID.');
        }
        $text = CompanyContext::run($run->turn->companyId, fn () => (new AppointmentAgreed)->noticeText([], app(NoticedAppointments::class)->of($id)));
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o domluveném termínu', About::areaOf(AcceptOfferedTime::class));
        $facts = json_encode(['appointment_id' => $id, 'state' => $result->data['state'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new ToolOutcome(TurnNotice::saying(self::AGREED, $this->notice->heard($run, $proposalId))."\n".$facts, false, $result->invocationId, $proposalId, notice: new ToolNotice($text));
    }
}
