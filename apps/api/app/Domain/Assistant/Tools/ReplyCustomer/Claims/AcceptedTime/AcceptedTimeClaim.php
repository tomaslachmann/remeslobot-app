<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\FollowUpAppointments;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HappenedInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RecordOnJob;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Illuminate\Support\Str;

/**
 * Tvrzení `accepted_time` (#1083, zakladatel 15. 11. 2026: „Bára svými slovy (Recommended)“: „Bára způsobem sobě
 * vlastním napíše, že je domluveno a na kdy. Kód čas zkontroluje proti termínu, který právě v tomto tahu potvrdila,
 * a pustí odpověď bez karty.“). Oporu dá jen domluvený termín zákazníka místnosti, jehož domluvu způsobilo volání
 * {@see ConfirmOfferedTimeTool} tohoto tahu (událost `appointment.agreed` z příkazu, který tah zapsal u výsledku
 * volání), nebo volání {@see CreateAppointmentTool} tohoto tahu, které čas s povolením oblasti termínů rovnou domluvilo
 * (#1790, zakladatel 5. 12. 2026, doslova: „bara ma podrzet termin a potvrdit sama a remeslnik az pozdeji to kdyztak
 * zrusit“). Rozhoduje příčinná vazba události na příkaz volání, ne text; podržení, které čeká na řemeslníka (bez
 * povolení, srážka), událost domluvy nemá a oporu nedá. Jiný domluvený termín oporu nedá, jeho čas dál říká tvrzení `appointment` (zakladatel 7. 11. 2026: „Bez
 * ceny a termínu sama (Recommended)“), a Bára dostane radu.
 *
 * Třída rizika volná: o čase rozhodl řemeslník, když ho nabídl, nebo povolením oblasti termínů, a zprávu o domluvě
 * dostal od nástroje, takže odpověď odejde bez karty a bez druhé zprávy řemeslníkovi. Čas do věty doplní kód.
 *
 * Druhá opora (oprava #1073, rozhodnutí orchestrátora 22. 11. 2026: varianta A (rozšířené `accepted_time`) + strop
 * velikosti schématu): nabídka času, který řemeslník právě potvrdil na kartě s jiným časem podržení ({@see TimeContent}),
 * na kterou tah navazuje. Zakladatel v #1073: „Řemeslník ho potvrdí nebo opraví na kartě a pak ho Bára zákazníkovi
 * nabídne.“; 9. 11. 2026: „Odpověď odejde rovnou (Recommended)“, „klikne na to, takze je to schvaleni vpodstate“.
 * Termín tím domluvený není, Bára ho zákazníkovi nabízí. Oporu dá jen termín čekající na zákazníka, když tah navazuje
 * na kartu, na které řemeslník čas potvrdil tlačítkem a příkaz karty se provedl ({@see FollowUpAppointments::confirmedTime()}),
 * karta míří na ten termín a termín má přesně její čas (všechny části, začátek i konec). Vlastní slova, jiný čas, jiná
 * karta, běžný tah ani myšlení ji nemají a čas dál říká `appointment` ke schválení. Nový druh tvrzení nevznikl kvůli
 * stropu gramatiky strict schémat: s jednou větví `anyOf` navíc v `reply_customer` Anthropic request zákaznického tahu
 * odmítl ({@see SchemaBudget::MAX_SCHEMA_SIZE}).
 */
final readonly class AcceptedTimeClaim implements Free, GuidesRetry, HappenedInTurn, RecordOnJob
{
    public const string NAME = 'accepted_time';

    public const string OTHER_APPOINTMENT = 'Tvrzení accepted_time platí jen pro termín, který se v tomto tahu domluvil přes confirm_offered_time nebo create_appointment. Nic neodešlo. Čas jiného termínu řekni tvrzením appointment.';

    public const string NOT_AGREED = 'Tenhle termín domluvený není a jeho čas řemeslník nepotvrdil na kartě, na kterou tah navazuje. Nic neodešlo. Domluvu ani čas zákazníkovi neříkej; když confirm_offered_time nic nepotvrdil, řiď se jeho výsledkem.';

    public function __construct(private AppointmentClaim $appointments, private EventLog $events, private TurnJournal $journal) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'appointment_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => ['type' => 'string', 'description' => 'Do pole id přepiš hodnotu appointment_id jednoho ze dvou termínů: z výsledku confirm_offered_time nebo create_appointment se stavem agreed v tomto tahu (termín je domluvený, napiš, že platí), nebo z otázky karty, na kterou tah navazuje, když na ní řemeslník nový čas právě potvrdil (termín ještě domluvený není: jen ho zákazníkovi nabízíš a zeptáš se, jestli se mu hodí). Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve čtvrtek 12. listopadu v 9:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $appointment = $this->standing($claim, $script);

        return $appointment === null ? null : AppointmentClaim::facts($appointment);
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->standing($claim, $script);

        return $appointment === null ? null : SpokenTime::on($appointment->startsAt(), Company::current()->timezone);
    }

    /** Domluvu způsobilo volání `confirm_offered_time` nebo `create_appointment` tohoto tahu, nebo čas termínu řemeslník právě potvrdil na kartě tahu. */
    public function happenedIn(array $claim, AssistantTurn $turn): bool
    {
        $id = $claim['appointment_id'] ?? null;
        $appointment = is_string($id) && Str::isUuid($id) ? Appointment::query()->find($id) : null;

        return match ($appointment?->state) {
            AppointmentState::Agreed => $this->agreedIn($appointment, $turn),
            AppointmentState::AwaitingCustomer => $this->confirmedOnCard($appointment, $turn),
            default => false,
        };
    }

    public function retryAdvice(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->appointments->ofCustomer($claim, $script);

        // Rada k tvrzení `appointment` jen u domluveného termínu (review #1089, kolo 2 L2): nabídku, která čeká, by
        // podepřelo a vznikla by karta s „ověřím“, i když nástroj radil zeptat se řemeslníka.
        return match ($appointment?->state) {
            null => null,
            AppointmentState::Agreed => self::OTHER_APPOINTMENT,
            default => self::NOT_AGREED,
        };
    }

    public function jobIds(array $ids): array
    {
        return $this->appointments->jobIds($ids);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    /**
     * Termín zákazníka místnosti, jehož čas tvrzení smí říct: domluvený, nebo čekající na zákazníka; ve kterém tahu, hlídá {@see self::happenedIn()}.
     *
     * @param  array<string, mixed>  $claim
     */
    private function standing(array $claim, ScriptContent $script): ?Appointment
    {
        $appointment = $this->appointments->ofCustomer($claim, $script);

        return in_array($appointment?->state, [AppointmentState::Agreed, AppointmentState::AwaitingCustomer], true) ? $appointment : null;
    }

    private function agreedIn(Appointment $appointment, AssistantTurn $turn): bool
    {
        $agreement = $this->events->latest(AppointmentAgreed::class, strtolower($appointment->id));
        if ($agreement === null) {
            return false;
        }
        $steps = $this->journal->steps($turn);

        return in_array($agreement->causationId, [...$steps->invocations(ConfirmOfferedTimeTool::NAME), ...$steps->invocations(CreateAppointmentTool::NAME)], true);
    }

    /** Tah navazuje na kartu, na které řemeslník čas termínu potvrdil tlačítkem, a termín má přesně její čas. */
    private function confirmedOnCard(Appointment $appointment, AssistantTurn $turn): bool
    {
        // Z kontejneru až při čtení: druhy návrhů vedou přes odložené příkazy zpět k registru tvrzení (cyklus závislostí).
        $confirmed = app(FollowUpAppointments::class)->confirmedTime($turn);

        return $confirmed !== null && $confirmed['appointment_id'] === $appointment->id && self::instants($confirmed['parts']) === self::instants($appointment->parts());
    }

    /**
     * Začátky a konce částí jako okamžiky, seřazené.
     *
     * @param  list<TimeRange>  $ranges
     * @return list<array{int, int}>
     */
    private static function instants(array $ranges): array
    {
        $pairs = array_map(fn (TimeRange $part) => [$part->start->getTimestamp(), $part->end->getTimestamp()], $ranges);
        sort($pairs);

        return $pairs;
    }
}
