<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HappenedInTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Illuminate\Support\Str;

/**
 * Tvrzení `accepted_time` (#1083, zakladatel 15. 11. 2026: „Bára svými slovy (Recommended)“: „Bára způsobem sobě
 * vlastním napíše, že je domluveno a na kdy. Kód čas zkontroluje proti termínu, který právě v tomto tahu potvrdila,
 * a pustí odpověď bez karty.“). Oporu dá jen domluvený termín zákazníka místnosti, jehož domluvu způsobilo volání
 * {@see ConfirmOfferedTimeTool} tohoto tahu (událost `appointment.agreed` z příkazu, který tah zapsal u výsledku
 * volání). Jiný domluvený termín oporu nedá, jeho čas dál říká tvrzení `appointment` (zakladatel 7. 11. 2026: „Bez
 * ceny a termínu sama (Recommended)“), a Bára dostane radu.
 *
 * Třída rizika volná: o čase rozhodl řemeslník, když ho nabídl, a zprávu o domluvě dostal od nástroje, takže
 * odpověď odejde bez karty a bez druhé zprávy řemeslníkovi. Čas do věty doplní kód.
 *
 * Druhá opora (oprava #1073, rozhodnutí orchestrátora 22. 11. 2026, varianta A): nabídka času, který řemeslník právě
 * potvrdil na kartě s jiným časem podržení ({@see TimeContent}), na kterou tah navazuje. Zakladatel v #1073: „Řemeslník
 * ho potvrdí nebo opraví na kartě a pak ho Bára zákazníkovi nabídne.“; 9. 11. 2026: „Odpověď odejde rovnou
 * (Recommended)“, „klikne na to, takze je to schvaleni vpodstate“. Oporu dá jen termín čekající na zákazníka, když tah
 * navazuje na kartu `appointment_time` vyřízenou s provedeným příkazem, karta míří na ten termín a termín má přesně
 * její čas (všechny části, začátek i konec). Jiný čas, jiná karta, běžný tah ani myšlení ji nemají a čas dál říká
 * `appointment` ke schválení. Nový druh tvrzení nevznikl kvůli stropu gramatiky strict schémat: s jednou větví
 * `anyOf` navíc v `reply_customer` Anthropic request zákaznického tahu odmítl ({@see SchemaBudget::MAX_SCHEMA_NODES}).
 */
final readonly class AcceptedTimeClaim implements ClaimKind, Free, GuidesRetry, HappenedInTurn
{
    public const string NAME = 'accepted_time';

    public const string OTHER_APPOINTMENT = 'Tvrzení accepted_time platí jen pro termín, který jsi v tomto tahu potvrdila přes confirm_offered_time. Nic neodešlo. Čas jiného termínu řekni tvrzením appointment.';

    public const string NOT_AGREED = 'Tenhle termín domluvený není a jeho čas řemeslník nepotvrdil na kartě, na kterou tah navazuje. Nic neodešlo. Domluvu ani čas zákazníkovi neříkej; když confirm_offered_time nic nepotvrdil, řiď se jeho výsledkem.';

    public function __construct(private AppointmentClaim $appointments, private EventLog $events, private TurnJournal $journal, private TurnFollowUps $followUps) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'appointment_id' => ['type' => 'string', 'description' => 'appointment_id z výsledku confirm_offered_time v tomto tahu (termín je teď domluvený), nebo z otázky karty, na kterou tah navazuje, když na ní řemeslník nový čas právě potvrdil (termín čeká na zákazníka, nabídni mu ho). Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve čtvrtek 12. listopadu v 9:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        return $this->standing($claim, $script)?->facts(Company::current()->timezone);
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->standing($claim, $script);

        return $appointment === null ? null : SpokenTime::on($appointment->startsAt(), Company::current()->timezone);
    }

    /** Domluvu způsobilo volání `confirm_offered_time` tohoto tahu, nebo čas termínu řemeslník právě potvrdil na kartě tahu. */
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

        return $agreement !== null && in_array($agreement->causationId, $this->journal->steps($turn)->invocations(ConfirmOfferedTimeTool::NAME), true);
    }

    /** Tah navazuje na kartu s jiným časem vyřízenou s provedeným příkazem, karta míří na termín a termín má přesně její čas. */
    private function confirmedOnCard(Appointment $appointment, AssistantTurn $turn): bool
    {
        $cardId = $this->followUps->of($turn);
        $card = $cardId === null ? null : Proposal::query()->find($cardId);

        return $card !== null && ($card->payload['kind'] ?? null) === TimeContent::NAME && $card->outcome === SettlementOutcome::Answered
            && ($card->payload['appointment_id'] ?? null) === $appointment->id && self::sameTime($card->payload['parts'] ?? null, $appointment);
    }

    private static function sameTime(mixed $cardParts, Appointment $appointment): bool
    {
        $parts = IsoTimeRange::listFromFields($cardParts);

        return $parts !== null && self::instants($parts) === self::instants($appointment->parts());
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
