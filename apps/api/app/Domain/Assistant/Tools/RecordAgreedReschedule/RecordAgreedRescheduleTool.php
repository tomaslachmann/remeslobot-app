<?php

namespace App\Domain\Assistant\Tools\RecordAgreedReschedule;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\RecordAgreedReschedule;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Přesun termínu domluvený mimo aplikaci z věty řemeslníka (#1601, cesta #1598): `record_agreed_reschedule(said,
 * appointment_id, parts)`. Řemeslník řekne „s Novákem jsem to přesunul na čtvrtek na deset“ a Bára přesun zapíše rovnou
 * jako domluvený ({@see RecordAgreedReschedule}), bez karty; zákazník nic nedostane. Zakladatel 25. 11. 2026: „Sama na
 * výslovný pokyn (Doporučeno)“, zapíše hned a v deníku zůstane krok (`AgreedRescheduleStep` pod jménem tohoto nástroje).
 * Je to i cesta pro zákazníka, kterému není kam napsat: karta {@see RescheduleAppointmentTool} pro něj nevznikne.
 *
 * Výslovný pokyn hlídá {@see HisWordsInTurn}; termín a čas {@see MovableAppointment} stejně jako u karty. Jen režim řemeslníka.
 */
final readonly class RecordAgreedRescheduleTool implements TurnTool
{
    public const string NAME = 'record_agreed_reschedule';

    private const string DESCRIPTION = 'Zapíše přesun termínu, který má řemeslník se zákazníkem už domluvený mimo aplikaci (po telefonu, osobně), rovnou jako domluvený: termín bude v novém čase a zákazník nic nedostane. '
        .'Volej jen tehdy, když řemeslník v téhle zprávě výslovně řekne, že přesun je s ním domluvený, nebo ať ho zapíšeš jako domluvený. Když z jeho slov nepoznáš, jestli je to domluvené, nebo se má zákazník zeptat, nevolej to a zeptej se: „Máš to s ním domluvené, nebo se ho mám zeptat?“ Když se ho má zeptat, volej '.RescheduleAppointmentTool::NAME.'. '
        .'Termín najdi přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id; parts nového času pošli stejně jako u record_agreed_appointment. '
        .'Když je nový čas obsazený, nic se nezapsalo: řekni mu s čím a podle get_free_time mu nabídni volno. Po zápisu mu řekni, na kdy jsi termín přesunula.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, že přesun je se zákazníkem domluvený (nebo ať ho zapíšeš jako domluvený), doslova z jeho zprávy, jak ji napsal; ne jen čas. Nic nepřidávej.';

    public const string RECORDED = 'Přesun je zapsaný jako domluvený, termín platí v novém čase. Zákazník nic nedostal. Řekni řemeslníkovi, na kdy jsi termín přesunula. Termín: %s';

    public const string ALREADY_RECORDED = 'Přesun už je zapsaný, nic nového se nezapsalo. Termín: %s';

    public const string CHANGED = MovableAppointment::NOT_MOVED.'Termín se mezitím změnil. Přečti si ho znovu (get_day_schedule, get_week_schedule nebo get_record) a řekni mu, jak to s ním je.';

    /** Věty pro čas, který drží jiný termín: jako zápis domluveného termínu. */
    private const array TAKEN = ['time_taken' => RecordAgreedAppointmentTool::TIME_TAKEN, 'collides' => RecordAgreedAppointmentTool::COLLIDES];

    public function __construct(private Actions $actions, private HisWordsInTurn $words) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Schéma `parts` nového času, jaké má `record_agreed_appointment`; sdílí ho karta přesunu.
     *
     * @return array<string, mixed>
     */
    public static function partsSchema(): array
    {
        $time = ['type' => ['string', 'null'], 'description' => 'HH:MM, nebo null.'];

        return ['type' => 'array', 'description' => 'Dny nového času. from_time a to_time jsou HH:MM v pásmu firmy (konec dne 24:00), null = neřekl.', 'items' => [
            'type' => 'object',
            'properties' => ['date' => ['type' => 'string', 'description' => 'Den RRRR-MM-DD.'], 'from_time' => $time, 'to_time' => $time],
            'required' => ['date', 'from_time', 'to_time'],
            'additionalProperties' => false,
        ]];
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'appointment_id' => ['type' => 'string', 'description' => 'ID termínu (z get_day_schedule, get_week_schedule nebo get_record).'],
                'parts' => self::partsSchema(),
            ],
            'required' => ['said', 'appointment_id', 'parts'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazníkovi nikdy. */
    public function riskType(): string
    {
        return RecordAgreedReschedule::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CancellableAppointment::person($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(HisWordsInTurn::NOT_HIS_WORDS);
        }
        $timezone = TradesmanCalendar::timezone($run);
        // Klíč ze vstupu, ne z termínu: obnovený tah najde hotový přesun dřív, než původní termín (už nahrazený) odmítne.
        $key = InvocationKeys::fromMessage('agreed_reschedule', $run->turn->lastInput(), (string) CancellableAppointment::id($call), hash('sha256', json_encode($call->input['parts'] ?? null, JSON_THROW_ON_ERROR)));
        $done = $this->actions->completed($run->actor(), RecordAgreedReschedule::class, $key);
        if ($done !== null) {
            return ToolOutcome::fromAction($done, sprintf(self::ALREADY_RECORDED, $this->summary($run, $done, $timezone)));
        }
        $appointment = MovableAppointment::open($call, $run->turn->companyId);
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $during = CompanyContext::run($run->turn->companyId, fn (): array|string => MovableAppointment::during($appointment, $call->input['parts'] ?? null, $timezone, $run->turn->companyId, self::TAKEN));
        if (is_string($during)) {
            return ToolOutcome::error($during);
        }
        $result = $this->actions->run($run->actor(), new RecordAgreedReschedule($appointment->id, $during, $appointment->version), $key);

        return $result->ok()
            ? ToolOutcome::fromAction($result, sprintf($result->replayed ? self::ALREADY_RECORDED : self::RECORDED, $this->summary($run, $result, $timezone)))
            : ToolOutcome::fromAction($result, $this->refused($run, $result));
    }

    /** Proč se nic nezapsalo, po pravdě. */
    private function refused(ToolRun $run, Result $result): string
    {
        if ($result->outcome === Outcome::Conflict) {
            return self::CHANGED;
        }
        $code = $result->rejectionCode('');

        return MovableAppointment::taken($code, $result->data, $run->turn->companyId, self::TAKEN) ?? match ($code) {
            CancelForTradesman::STARTED => MovableAppointment::STARTED,
            ProposeAppointmentTime::RESCHEDULE_PENDING => sprintf(MovableAppointment::PENDING, is_string($result->data['appointment_id'] ?? null) ? $result->data['appointment_id'] : ''),
            'transition_not_allowed' => self::CHANGED,
            default => MovableAppointment::NOT_MOVED.(string) $result->reason,
        };
    }

    /** Přesunutý termín pro model: id, stav a části nového času v pásmu firmy, z databáze (i u obnoveného tahu). */
    private function summary(ToolRun $run, Result $result, Timezone $timezone): string
    {
        $id = $result->data['appointment_id'] ?? null;
        $parts = CompanyContext::run($run->turn->companyId, fn (): array => is_string($id) ? (Appointment::query()->find($id)?->parts() ?? []) : []);

        return json_encode([
            'appointment_id' => $id,
            'state' => $result->data['state'] ?? null,
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $parts),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
