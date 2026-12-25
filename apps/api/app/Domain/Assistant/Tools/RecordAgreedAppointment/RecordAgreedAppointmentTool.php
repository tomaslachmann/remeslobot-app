<?php

namespace App\Domain\Assistant\Tools\RecordAgreedAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Termín domluvený mimo aplikaci z věty řemeslníka (#1599, story #1597 UC-2b): `record_agreed_appointment(said, job_id,
 * kind?, parts?, appointment_id?)`. Řemeslník řekne „s Horákovou domluveno pondělí až středa“ a Bára termín zapíše rovnou
 * jako domluvený ({@see RecordAgreedAppointment}, #1598), bez karty; zákazník teď nic nedostane, jen den předem připomínku,
 * když mu je kam psát (zakladatel 4. 12. 2026 k #1598: „Posílat (Doporučeno)“). Zakladatel 25. 11. 2026:
 * „Sama na výslovný pokyn (Doporučeno)“, zapíše hned a v deníku zůstane krok, který jde vrátit (krok
 * `AgreedAppointmentStep` pod jménem tohoto nástroje).
 *
 * Výslovný pokyn hlídá {@see HisWordsInTurn}: `said` jsou doslova jeho slova z tohoto tahu, jinak se nic nezapíše. Jestli
 * je to domluvené, nebo se má Bára zákazníka zeptat (zakladatel 18. 11. 2026 v #1164), kdo, kdy a jaký druh, pozná model
 * (ADR 0041); kód ověřuje zakázku ve firmě tahu, tvar času a co hlídá akce (otevřená zakázka, volno, srážka s čekajícím
 * termínem). Den bez času a zaměření bez konce doplní kalendář ({@see AgreedParts}).
 *
 * Člověka ani zakázku nezakládá: zakázka, kterou ve firmě nenajde, je pravdivé „nenalezeno“. TODO(#1563): člověk z věty;
 * TODO(#55): zakázka z věty. Když se má Bára zákazníka teprve zeptat, nabídne mu čas kartou `offer_appointment`
 * ({@see self::ASKING}).
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class RecordAgreedAppointmentTool implements ChangesAppointments
{
    public const string NAME = 'record_agreed_appointment';

    /** Cesta „zeptej se ho“: čas zákazníkovi nabídne karta (#1599). */
    private const string ASKING = 'Když chce, ať se zákazníka zeptáš, tohle nevolej a čas mu nabídni přes '.OfferAppointmentTool::NAME.'. ';

    private const string DESCRIPTION = 'Zapíše termín, který má řemeslník se zákazníkem už domluvený mimo aplikaci (po telefonu, osobně), rovnou jako domluvený. Zákazník teď nic nedostane; den předem mu může přijít připomenutí termínu, když mu je kam psát. '
        .'Volej jen tehdy, když řemeslník v téhle zprávě výslovně řekne, že je to s ním domluvené, nebo ať to zapíšeš jako domluvené. Když z jeho slov nepoznáš, jestli je to domluvené, nebo se má zákazník teprve zeptat, nevolej to a zeptej se: „Máš to s ním domluvené, nebo se ho mám zeptat?“ '.self::ASKING
        .'Zakázku najdi přes search_records nebo get_record; když člověk nebo zakázka v šuplíku nejsou, nic nezakládej a řekni mu to. '
        .'Nový čas: kind (survey = zaměření, work = práce; když to z věty nepoznáš, zeptej se „Zaměření, nebo práce?“) a parts den po dni (zaměření je jeden den). Den bez času (from_time i to_time null) zablokuje pracovní dobu toho dne; zaměření bez konce stačí se začátkem, délku doplní nastavení. Práce na víc dní se začátkem jen první den („od pondělí 7:00 do středy“): první den jen from_time, další dny bez času; první den skončí s pracovní dobou. Když u práce chybí poslední den nebo konec, zeptej se „Do kdy to mám blokovat?“. '
        .'Když zákazník kývl na termín, který na něj už čeká, pošli místo času jeho appointment_id. '
        .'Když výsledek řekne, že čas je obsazený, nic se nezapsalo: řekni mu s čím a podle get_free_time mu nabídni volno. Když čas drží čekající termín jiného zákazníka, řekni mu čí a zeptej se, co s ním; tomu zákazníkovi nic nepiš. Po zápisu mu řekni, co jsi zapsala jako domluvené a že to jde vrátit.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, že je termín se zákazníkem domluvený (nebo ať ho zapíšeš jako domluvený), doslova z jeho zprávy, jak ji napsal; ne jen čas. Nic nepřidávej.';

    private const string PARTS_DESCRIPTION = 'Dny termínu. from_time a to_time jsou HH:MM v pásmu firmy (konec dne 24:00), null = neřekl.';

    public const string RECORDED = 'Termín je zapsaný jako domluvený. Zákazník teď nic nedostal; den předem mu může přijít připomenutí termínu, když mu je kam psát. Řekni řemeslníkovi, že jsi termín zapsala jako domluvený (kdy přesně) a že to jde vrátit. Termín: %s';

    public const string ALREADY_RECORDED = 'Termín už je zapsaný, nic nového se nezapsalo. Termín: %s';

    public const string NOT_RECORDED = 'Termín se nezapsal. ';

    public const string TIME_OR_OFFERED = self::NOT_RECORDED.'Pošli buď kind a parts nového času, nebo appointment_id termínu, který na zákazníka čeká, ne obojí.';

    public const string TIME_TAKEN = self::NOT_RECORDED.'V tom čase už má domluvený jiný termín. Řekni mu to a podle get_free_time mu nabídni volno.';

    /** Srážka s čekajícím termínem jiného zákazníka: zakladatel 4. 12. 2026 k #1598 „Odmítnout a zeptat (Doporučeno)“. */
    public const string COLLIDES = self::NOT_RECORDED.'Ten čas drží termín, který čeká na potvrzení: %s. Řekni mu, čí je, a zeptej se, co s ním; tomu zákazníkovi nic nepiš.';

    public const string NO_APPOINTMENT = self::NOT_RECORDED.'Takový termín u téhle zakázky nenajdu. Najdi ho v open_proposals nebo kalendáři a pošli jeho appointment_id.';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    public function __construct(private Actions $actions, private AppointmentKinds $kinds, private HisWordsInTurn $words) {}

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
                'job_id' => ['type' => 'string', 'description' => 'ID zakázky (z search_records nebo get_record).'],
                'kind' => ['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh nového termínu; vynech u appointment_id.'],
                'parts' => AgreedParts::schema(self::PARTS_DESCRIPTION),
                'appointment_id' => ['type' => 'string', 'description' => 'Termín zakázky, který čeká na zákazníka a zákazník na něj kývl mimo aplikaci; pak kind a parts vynech.'],
            ],
            'required' => ['said', 'job_id'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazníkovi nikdy. */
    public function riskType(): string
    {
        return RecordAgreedAppointment::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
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
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::NOT_RECORDED.ucfirst(JobPerson::NOT_FOUND));
        }
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }
        $command = $this->command($call, $run, $jobId);
        if (is_string($command)) {
            return ToolOutcome::error($command);
        }
        $key = InvocationKeys::fromMessage('agreed_appointment', $run->turn->lastInput(), $jobId, $command->appointmentId ?? '', $command->kind->value ?? '', ...array_map(fn (TimeRange $range) => $range->start->timestamp.'-'.$range->end->timestamp, $command->during));
        try {
            $result = $this->actions->run($run->actor(), $command, $key);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NO_APPOINTMENT);
        }

        return $result->ok()
            ? ToolOutcome::fromAction($result, sprintf($result->replayed ? self::ALREADY_RECORDED : self::RECORDED, $this->summary($run, $result, $command)))
            : ToolOutcome::fromAction($result, $this->refused($run, $result));
    }

    /** Příkaz ze vstupu: nabídnutý termín, nebo nový čas; instruktivní chyba, když vstup nemá právě jednu podobu. */
    private function command(ToolCall $call, ToolRun $run, string $jobId): RecordAgreedAppointment|string
    {
        $appointmentId = is_string($call->input['appointment_id'] ?? null) && $call->input['appointment_id'] !== '' ? $call->input['appointment_id'] : null;
        $kind = AppointmentKind::tryFrom(is_string($call->input['kind'] ?? null) ? $call->input['kind'] : '');
        $parts = $call->input['parts'] ?? [];
        if ($appointmentId !== null) {
            return match (true) {
                $kind !== null || $parts !== [] => self::TIME_OR_OFFERED,
                ! Str::isUuid($appointmentId) => self::NO_APPOINTMENT,
                default => new RecordAgreedAppointment($jobId, appointmentId: strtolower($appointmentId)),
            };
        }
        if ($kind === null) {
            return self::TIME_OR_OFFERED;
        }
        $during = CompanyContext::run($run->turn->companyId, fn () => app(AgreedParts::class)->of($kind, $parts, TradesmanCalendar::worker($run), TradesmanCalendar::timezone($run)));

        return is_string($during) ? $during : new RecordAgreedAppointment($jobId, $kind, $during);
    }

    /** Proč se nic nezapsalo, po pravdě; srážka s čekajícím termínem řekne, čí ten termín je. */
    private function refused(ToolRun $run, Result $result): string
    {
        $code = $result->rejectionCode('');

        return self::taken($code, $result->data, $run->turn->companyId, self::TIME_TAKEN, self::COLLIDES) ?? match ($code) {
            RecordAgreedAppointment::TIME_OR_OFFERED => self::TIME_OR_OFFERED,
            default => self::NOT_RECORDED.(string) $result->reason,
        };
    }

    /**
     * Věta nástroje termínu pro čas, který drží jiný termín: `time_taken` (domluvený), nebo `collides_with_hold`
     * (čekající, řekne čí); `null` pro jiné odmítnutí. Jediný převod pro zápis, nabídku i přesun termínu (review #1920 S4).
     *
     * @param  array<string, mixed>  $data  data odmítnutí
     * @param  string  $collides  věta srážky s `%s` pro držitele ({@see self::holder()})
     */
    public static function taken(string $code, array $data, string $companyId, string $timeTaken, string $collides): ?string
    {
        return match ($code) {
            'time_taken' => $timeTaken,
            'collides_with_hold' => sprintf($collides, self::holder($companyId, $data['collides_with_appointment_id'] ?? null)),
            default => null,
        };
    }

    /**
     * Čí je čekající termín, který čas drží: zákazník (jméno, když ho firma zná, a ID pro get_record) a zakázka jako JSON
     * pro model. Čte i nabídka termínu (`offer_appointment`), ať srážku řekne stejně.
     */
    public static function holder(string $companyId, mixed $appointmentId): string
    {
        return CompanyContext::run($companyId, function () use ($appointmentId): string {
            $appointment = is_string($appointmentId) ? Appointment::query()->find($appointmentId) : null;
            $job = $appointment === null ? null : Job::query()->with('customer')->find($appointment->job_id);

            return json_encode(['appointment_id' => $appointmentId, 'customer' => $job?->customer?->display_name, 'customer_id' => $job?->customer_person_id, 'job_id' => $job?->id, 'job' => $job?->title], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        });
    }

    /** Zapsaný termín pro model: id, stav a části v pásmu firmy (nabídnutý termín má své části v databázi). */
    private function summary(ToolRun $run, Result $result, RecordAgreedAppointment $command): string
    {
        $id = $result->data['appointment_id'] ?? null;
        $parts = $command->during !== [] ? $command->during
            : CompanyContext::run($run->turn->companyId, fn (): array => is_string($id) ? (Appointment::query()->find($id)?->parts() ?? []) : []);
        $timezone = TradesmanCalendar::timezone($run);

        return json_encode([
            'appointment_id' => $id,
            'state' => $result->data['state'] ?? null,
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $parts),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
