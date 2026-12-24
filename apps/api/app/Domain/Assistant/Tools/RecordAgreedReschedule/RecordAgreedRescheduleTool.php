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
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\AgreedParts;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Přesun termínu domluvený mimo aplikaci z věty řemeslníka (#1913, díl B z #1601; story #1597 UC-3):
 * `record_agreed_reschedule(said, appointment_id, parts)`. Řemeslník řekne „s Novákem jsme si to přehodili na čtvrtek
 * v 9“ a Bára přesun zapíše rovnou jako domluvený ({@see RecordAgreedReschedule}), bez karty; zákazníkovi nic neodchází.
 * Zapisuje rovnou jako ostatní domluvené zápisy termínů (`record_agreed_*`, zakladatel 25. 11. 2026: „Sama na výslovný
 * pokyn (Doporučeno)“) a v deníku zůstane krok (`AgreedRescheduleStep` pod jménem tohoto nástroje).
 *
 * Je to i cesta pro zákazníka, kterému není kam napsat: kartu {@see RescheduleAppointmentTool} pro něj založit nejde
 * a odkáže sem; Bára pak řemeslníkovi řekne, že zákazníkovi to nenapíše ({@see self::UNREACHABLE}).
 * Výslovný pokyn hlídá {@see HisWordsInTurn}; termín a stav {@see MovableAppointment} stejně jako u karty, nový čas
 * {@see MovableAppointment::agreed()} (minulý čas projde, zpětný zápis jde). Obsazený čas má věty zápisu domluveného
 * termínu ({@see RecordAgreedAppointmentTool}). Jen režim řemeslníka. TODO(#746): texty bez evalu.
 */
final readonly class RecordAgreedRescheduleTool implements ChangesAppointments
{
    public const string NAME = 'record_agreed_reschedule';

    private const string DESCRIPTION = 'Zapíše přesun termínu rovnou jako domluvený, bez karty: termín bude v novém čase a zákazník nic nedostane. '
        .'Volej, když řemeslník v téhle zprávě výslovně řekne, že přesun má se zákazníkem domluvený mimo aplikaci (po telefonu, osobně), nebo ať ho zapíšeš jako domluvený. Když z jeho slov nepoznáš, jestli je to domluvené, nebo se má zákazník zeptat, nevolej to a zeptej se: „Máš to s ním domluvené, nebo se ho mám zeptat?“ Když se ho máš zeptat, přesuň termín přes '.RescheduleAppointmentTool::NAME.'. '
        .'Volej to i tehdy, když řemeslník chce termín přesunout a '.RescheduleAppointmentTool::NAME.' řekne, že zákazníkovi teď nemáš kam napsat. '
        .'Termín najdi přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id; když jeho slovům sedí víc termínů, nevolej to a zeptej se, který myslí. parts nového času pošli stejně jako u record_agreed_appointment. '
        .'Když je nový čas obsazený, nic se nezapsalo: řekni mu s čím a podle get_free_time mu nabídni volno.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, že přesun je se zákazníkem domluvený, nebo ať termín přesuneš, doslova z jeho zprávy, jak ji napsal; ne jen čas. Nic nepřidávej.';

    public const string RECORDED = 'Přesun je zapsaný jako domluvený: termín platí v novém čase a zákazník nic nedostal. Řekni řemeslníkovi, na kdy jsi termín přesunula. Termín: %s';

    /** Zákazník bez kanálu (#1913): přesun mu z aplikace nepřijde. */
    public const string UNREACHABLE = ' Zákazníkovi teď není kam napsat: řekni řemeslníkovi, že zákazníkovi to nenapíšeš.';

    public const string ALREADY_RECORDED = 'Přesun už je z téže zprávy zapsaný, nic dalšího se nezměnilo. Termín: %s';

    public const string CHANGED = MovableAppointment::NOT_MOVED.'Termín se mezitím změnil. Přečti si ho znovu (get_day_schedule, get_week_schedule nebo get_record) a řekni mu, jak to s ním je.';

    public function __construct(private Actions $actions, private HisWordsInTurn $words) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'appointment_id' => ['type' => 'string', 'description' => 'ID termínu (z get_day_schedule, get_week_schedule nebo get_record).'],
                'parts' => AgreedParts::schema('Dny nového času. from_time a to_time jsou HH:MM v pásmu firmy (konec dne 24:00), null = neřekl.'),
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

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function defer(ToolCall $call, ToolRun $run): null
    {
        return null;
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(HisWordsInTurn::NOT_HIS_WORDS);
        }
        // Klíč ze vstupu, ne z termínu: obnovený tah najde hotový přesun dřív, než původní (už nahrazený) termín odmítne.
        $key = InvocationKeys::fromMessage('agreed_reschedule', $run->turn->lastInput(), CancellableAppointment::id($call) ?? '', hash('sha256', json_encode($call->input['parts'] ?? null, JSON_THROW_ON_ERROR)));
        $done = $this->actions->completed($run->actor(), RecordAgreedReschedule::class, $key);
        if ($done !== null && $done->ok()) {
            return ToolOutcome::fromAction($done, sprintf(self::ALREADY_RECORDED, $this->summary($run, $done)));
        }
        $appointment = MovableAppointment::open($call, $run->turn->companyId);
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $during = CompanyContext::run($run->turn->companyId, fn (): array|string => MovableAppointment::agreed($appointment, $call->input['parts'] ?? null, TradesmanCalendar::timezone($run), $run->turn->companyId));
        if (is_string($during)) {
            return ToolOutcome::error($during);
        }
        $result = $this->actions->run($run->actor(), new RecordAgreedReschedule($appointment->id, $during, $appointment->version), $key);
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, $this->refused($run, $result));
        }
        if ($result->replayed) {
            return ToolOutcome::fromAction($result, sprintf(self::ALREADY_RECORDED, $this->summary($run, $result)));
        }
        $unreachable = CompanyContext::run($run->turn->companyId, fn (): bool => ! app(ReachableRoom::class)->reaches(JobCustomer::of($appointment->job_id)));

        return ToolOutcome::fromAction($result, sprintf(self::RECORDED, $this->summary($run, $result)).($unreachable ? self::UNREACHABLE : ''));
    }

    /** Proč se nic nepřesunulo, po pravdě; obsazený čas řekne stejně jako zápis domluveného termínu. */
    private function refused(ToolRun $run, Result $result): string
    {
        if ($result->outcome === Outcome::Conflict) {
            return self::CHANGED;
        }
        $code = $result->rejectionCode('');
        $pending = $result->data['appointment_id'] ?? null;

        return RecordAgreedAppointmentTool::taken($code, $result->data, $run->turn->companyId, RecordAgreedAppointmentTool::TIME_TAKEN, RecordAgreedAppointmentTool::COLLIDES) ?? match ($code) {
            CancelForTradesman::STARTED => MovableAppointment::STARTED,
            ProposeAppointmentTime::RESCHEDULE_PENDING => sprintf(MovableAppointment::PENDING, is_string($pending) ? $pending : ''),
            default => MovableAppointment::NOT_MOVED.(string) $result->reason,
        };
    }

    /** Přesunutý termín pro model: id, stav a nový čas v pásmu firmy. */
    private function summary(ToolRun $run, Result $result): string
    {
        $timezone = TradesmanCalendar::timezone($run);
        $at = fn (string $key): ?string => is_int($result->data[$key] ?? null) ? IsoTimeRange::instantIn(CarbonImmutable::createFromTimestampUTC($result->data[$key]), $timezone) : null;

        return json_encode(['appointment_id' => $result->data['appointment_id'] ?? null, 'state' => $result->data['state'] ?? null, 'starts_at' => $at('starts_unix'), 'ends_at' => $at('ends_unix')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
