<?php

namespace App\Domain\Assistant\Tools\CancelMistakenAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelMistakenAppointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Vrácení termínu zapsaného omylem, o kterém zákazník neví (#1602, story #1597 UC-4; zakladatel 25. 11. 2026: „Sama na
 * výslovný pokyn (Doporučeno)“): `cancel_mistaken_appointment(said, appointment_id)`. Bára termín zruší hned, bez zprávy,
 * a v deníku zůstane krok `CancelMistakenAppointmentStep`. Třída rizika je typ akce {@see CancelMistakenAppointment}
 * (volná za uživatele, zákazníkovi nikdy); že zákazník o termínu neví, doloží akce ze záznamů, ne model. Když to doložit
 * nejde, nic se nezruší a Bára nabídne kartu se zprávou ({@see CancelAppointmentTool}).
 *
 * Idempotence po zprávě a termínu: obnovený tah dostane hotový výsledek dřív, než se termín znovu čte (review #1792 L1),
 * takže řekne „už zrušený z téže zprávy“, ne „už skončil“. Jen režim řemeslníka.
 */
final readonly class CancelMistakenAppointmentTool implements ChangesAppointments
{
    public const string NAME = 'cancel_mistaken_appointment';

    private const string DESCRIPTION = 'Zruší termín bez zprávy zákazníkovi, když ti řemeslník v téhle zprávě výslovně řekne, že ho zapsal omylem a zákazník o něm neví („to jsem zapsal omylem, zruš to“). Domluvený termín se zruší, nabídka se stáhne, zákazník nic nedostane. '
        .'Termín najdi přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id; když jeho slovům sedí víc termínů, zeptej se, který myslí. '
        .'Kód to pustí jen u termínu, který řemeslník zapsal jako domluvený mimo aplikaci a zákazník k němu z aplikace nic nedostal, nebo u zákazníka, kterému teď není kam napsat, takže zprávu stejně dostat nemůže; jinak termín zruš přes '.CancelAppointmentTool::NAME.' se zprávou. Když nevíš, jestli o něm zákazník ví, zeptej se: „Má mu to přijít zprávou, nebo o tom neví?“';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, ať termín zrušíš, doslova z jeho zprávy, jak ji napsal. Nic nepřidávej.';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    public const string CUSTOMER_KNOWS = CancellableAppointment::NOT_CANCELLED.'O tomhle termínu zákazník může vědět (dostal ho z aplikace), takže bez zprávy ho zrušit nejde. Řekni mu to a nabídni, že termín zrušíš se zprávou zákazníkovi ('.CancelAppointmentTool::NAME.'): zeptej se, co mu má napsat.';

    /** Výsledek podle stavu po zrušení; `%s` je JSON termínu (review #1792 L4: žádné obecné „jde to vrátit“). */
    public const array DONE = [
        'cancelled' => 'Termín je zrušený bez zprávy, zákazník nic nedostal. Řekni mu, který termín jsi zrušila (kdy přesně). Kdyby ho chtěl zpátky, zapíšeš ho znovu přes record_agreed_appointment, pokud bude čas volný. Termín: %s',
        'released' => 'Nabídka termínu je stažená bez zprávy, zákazník nic nedostal. Řekni mu, kterou nabídku jsi stáhla (kdy přesně). Termín: %s',
    ];

    /** Zákazníkovi není kam napsat: zrušení nedostane, i kdyby o termínu věděl (review #1792, 2. kolo L1). */
    public const string TELL_HIM_YOURSELF = ' Zákazníkovi teď není kam napsat, takže o zrušení se z aplikace nedozví: řekni řemeslníkovi, že pokud zákazník o termínu ví, musí mu dát vědět sám.';

    public const string ALREADY_CANCELLED = 'Termín už je z téže zprávy zrušený, nic dalšího se nezměnilo. Termín: %s';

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
            ],
            'required' => ['said', 'appointment_id'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): volná za uživatele, zákazníkovi nikdy. */
    public function riskType(): string
    {
        return CancelMistakenAppointment::class;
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
            return ToolOutcome::error(self::NOT_HIS_WORDS);
        }
        $key = InvocationKeys::fromMessage('mistaken_appointment', $run->turn->lastInput(), CancellableAppointment::id($call) ?? '');
        $done = $this->actions->completed($run->actor(), CancelMistakenAppointment::class, $key);
        if ($done !== null && $done->ok()) {
            return ToolOutcome::fromAction($done, sprintf(self::ALREADY_CANCELLED, $this->summary($run, $done)));
        }
        $appointment = CancellableAppointment::open($call, $run->turn->companyId);
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $result = $this->actions->run($run->actor(), new CancelMistakenAppointment($appointment->id, $appointment->version), $key);
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, $this->refused($result));
        }
        $template = $result->replayed ? self::ALREADY_CANCELLED : (self::DONE[is_string($state = $result->data['state'] ?? null) ? $state : ''] ?? self::DONE[AppointmentState::Cancelled->value]);
        $unreachable = CompanyContext::run($run->turn->companyId, fn (): bool => ! app(ReachableRoom::class)->reaches(JobCustomer::of($appointment->job_id)));

        return ToolOutcome::fromAction($result, sprintf($template, $this->summary($run, $result)).($unreachable ? self::TELL_HIM_YOURSELF : ''));
    }

    /** Proč se nic nezrušilo, po pravdě. */
    private function refused(Result $result): string
    {
        return CancellableAppointment::refused($result) ?? match ($result->rejectionCode('')) {
            CancelMistakenAppointment::CUSTOMER_KNOWS => self::CUSTOMER_KNOWS,
            default => CancellableAppointment::NOT_CANCELLED.(string) $result->reason,
        };
    }

    /** Zrušený termín pro model: id, stav a čas v pásmu firmy. */
    private function summary(ToolRun $run, Result $result): string
    {
        $timezone = TradesmanCalendar::timezone($run);
        $at = fn (string $key): ?string => is_int($result->data[$key] ?? null) ? IsoTimeRange::instantIn(CarbonImmutable::createFromTimestampUTC($result->data[$key]), $timezone) : null;

        return json_encode(['appointment_id' => $result->data['appointment_id'] ?? null, 'state' => $result->data['state'] ?? null, 'starts_at' => $at('starts_unix'), 'ends_at' => $at('ends_unix')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
