<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Assistant\AssistantTurn;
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
use App\Support\Time\SpokenTime;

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
 */
final readonly class AcceptedTimeClaim implements ClaimKind, Free, GuidesRetry, HappenedInTurn
{
    public const string NAME = 'accepted_time';

    public const string OTHER_APPOINTMENT = 'Tvrzení accepted_time platí jen pro termín, který jsi v tomto tahu potvrdila přes confirm_offered_time. Nic neodešlo. Čas jiného termínu řekni tvrzením appointment.';

    public const string NOT_AGREED = 'Tenhle termín domluvený není. Nic neodešlo. Domluvu ani čas zákazníkovi neříkej; když confirm_offered_time nic nepotvrdil, řiď se jeho výsledkem.';

    public function __construct(private AppointmentClaim $appointments, private EventLog $events, private TurnJournal $journal) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'appointment_id' => ['type' => 'string', 'description' => 'appointment_id z výsledku confirm_offered_time v tomto tahu: termín, který je teď domluvený. Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve čtvrtek 12. listopadu v 9:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        return $this->agreed($claim, $script)?->facts(Company::current()->timezone);
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->agreed($claim, $script);

        return $appointment === null ? null : SpokenTime::on($appointment->startsAt(), Company::current()->timezone);
    }

    public function happenedIn(array $claim, AssistantTurn $turn): bool
    {
        $id = $claim['appointment_id'] ?? null;
        $agreement = is_string($id) ? $this->events->latest(AppointmentAgreed::class, strtolower($id)) : null;

        return $agreement !== null && in_array($agreement->causationId, $this->journal->steps($turn)->invocations(ConfirmOfferedTimeTool::NAME), true);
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

    /** @param  array<string, mixed>  $claim */
    private function agreed(array $claim, ScriptContent $script): ?Appointment
    {
        $appointment = $this->appointments->ofCustomer($claim, $script);

        return $appointment?->state === AppointmentState::Agreed ? $appointment : null;
    }
}
