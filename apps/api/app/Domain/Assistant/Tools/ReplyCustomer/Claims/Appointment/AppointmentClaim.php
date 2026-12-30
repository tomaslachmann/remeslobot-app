<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\KnownToCustomer;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RecordOnJob;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Tvrzení `appointment` (návrh §2.2, #628): Bára zákazníkovi řekne čas jeho termínu. Termín ve
 * scénáři není, oporu dá jen termín zákazníka místnosti ({@see ScriptContent::$personId}), firma je
 * vždy z tahu. Termín, který skončil (uvolněný, zrušený), oporu nedá: zákazníkovi by se řekl čas,
 * který už neplatí (moje volba k #628). Kontrola dostane i stav termínu.
 *
 * Termín, který čeká na řemeslníka, oporu taky nedá. Zakladatel v #673: „Karta, až pak potvrdí
 * (Recommended)“: zákazníkovi Bára řekne, že to ověří, a řemeslník má k tomu jedinou otázku z podržení.
 * Bára proto dostane další pokus se sdělením, ať čas neříká (rozhodnutí manažera z review #706).
 *
 * Neznámý, cizí nebo skončený termín tah nekončí: `appointment_id` může být z paměti nástrojů a termín se mezitím
 * mohl zrušit, proto Bára dostane radu zjistit stav přes `get_job_details` (#1668, pravidlo průchodu nástroji
 * z #1492). Rada o cizím termínu nic neprozradí.
 *
 * Do věty kód doplní začátek termínu tak, jak by ho řekl člověk, u práce o víc dnech začátek první
 * části (moje volba k #628). Třída rizika jako u volného času (`slot`): zakladatel 7. 11. 2026: „Bez ceny
 * a termínu sama (Recommended)“. Domluvený termín je známý údaj ({@see known()}, #1990): o odpovědi třída nerozhoduje.
 */
final readonly class AppointmentClaim implements ConfirmUntilGranted, GuidesRetry, KnownToCustomer, RecordOnJob
{
    public const string NAME = 'appointment';

    public const string UNKNOWN = 'Tenhle termín u tohoto zákazníka neznám nebo už skončil (zrušený, uvolněný), nic neodešlo. Jeho termíny zjisti přes get_job_details.';

    private const string AWAITING_TRADESMAN = 'Tenhle termín ještě čeká, až ho řemeslník potvrdí, takže čas zákazníkovi neříkej. Nic neodešlo. Když k němu otázka čeká z dřívějška (pending_questions), nejdřív na ni odkaž přes ask_tradesman s waiting_for, ať řemeslník nedostane druhou. Pak zákazníkovi vlastními slovy napiš, že to ověříš a ozveš se, bez času a bez tvrzení o termínu.';

    private const string AGREED = 'Tenhle čas je domluvený termín tohoto zákazníka (appointment_id %s), jako volný ho neříkej. Nic neodešlo. Řekni mu ho tvrzením appointment a do jeho pole id dej uvedenou hodnotu appointment_id.';

    private const string AWAITING_CUSTOMER = 'Tenhle čas je termín tohoto zákazníka (appointment_id %s), který čeká na jeho odpověď (třeba nově navržený čas), jako volný ho neříkej. Nic neodešlo. Když tah navazuje na kartu, na které řemeslník tenhle čas právě potvrdil, nabídni mu ho tvrzením accepted_time a zeptej se, jestli se mu hodí. Jinak mu ho řekni tvrzením appointment. V obou případech dej uvedenou hodnotu appointment_id do pole id tvrzení.';

    public function __construct(private CustomerJobs $jobs) {}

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
            $this->idKey() => ['type' => 'string', 'description' => 'id termínu tohoto zákazníka (z výsledku create_appointment, get_job_details nebo z unheard_confirmations v místnosti). Termín, který ještě čeká na potvrzení řemeslníka, neříkej. Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve středu 11. listopadu v 9:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $appointment = $this->standing($claim, $script);

        return $appointment === null ? null : self::facts($appointment);
    }

    /**
     * Co o termínu dostane kontrola: stav, čas a název zakázky, ke které patří (#137), aby termín jiné zakázky nebrala
     * jako opravu dřív řečeného. Stejně u tvrzení `accepted_time`.
     *
     * @return array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>, job: string}
     */
    public static function facts(Appointment $appointment): array
    {
        return [...$appointment->facts(Company::current()->timezone), 'job' => Job::query()->findOrFail($appointment->job_id)->title];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->standing($claim, $script);

        return $appointment === null ? null : SpokenTime::on($appointment->startsAt(), Company::current()->timezone);
    }

    /**
     * Domluvený termín zákazník zná (zakladatel 13. 12. 2026: „Zopakuje sama“). Čas, který čeká na jeho odpověď, ne:
     * může být právě potvrzený řemeslníkem a zákazníkovi ještě neřečený (`accepted_time`).
     */
    public function known(array $claim, array $support): bool
    {
        return ($support['state'] ?? null) === AppointmentState::Agreed->value;
    }

    public function retryAdvice(array $claim, ScriptContent $script): string
    {
        return $this->ownAdvice($claim, $script) ?? self::UNKNOWN;
    }

    /**
     * Rada k termínu zákazníka místnosti, který čas pořád drží; `null` = termín není jeho, nebo skončil. Čte ji i rada
     * k času, který Bára řekla jako volný ({@see OwnAppointmentAdvice}): cizí termín tam radu mít nesmí.
     *
     * @param  array<string, mixed>  $claim
     */
    public function ownAdvice(array $claim, ScriptContent $script): ?string
    {
        $appointment = $this->ofCustomer($claim, $script);

        return match ($appointment?->state) {
            AppointmentState::AwaitingTradesman => self::AWAITING_TRADESMAN,
            AppointmentState::Agreed => sprintf(self::AGREED, $appointment->id),
            AppointmentState::AwaitingCustomer => sprintf(self::AWAITING_CUSTOMER, $appointment->id),
            default => null,
        };
    }

    public function jobIds(array $ids): array
    {
        return Appointment::query()->whereKey($ids)->get(['id', 'job_id'])->mapWithKeys(fn (Appointment $appointment): array => [$appointment->id => $appointment->job_id])->all();
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Bez opory nikdy nekončí: rada {@see retryAdvice()} má přednost. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    /**
     * Termín, jehož čas Bára zákazníkovi smí říct: neskončil a nečeká na řemeslníka.
     *
     * @param  array<string, mixed>  $claim
     */
    private function standing(array $claim, ScriptContent $script): ?Appointment
    {
        $appointment = $this->ofCustomer($claim, $script);

        return $appointment !== null && $appointment->state->occupiesTime() && $appointment->state !== AppointmentState::AwaitingTradesman ? $appointment : null;
    }

    /**
     * Termín zákazníka místnosti v jakémkoli stavu; cizí zákazník ani cizí firma ho nenajdou, termín zakázky
     * ke kontrole řemeslníka taky ne (#738). Podle `appointment_id` tvrzení; čte i tvrzení `accepted_time` (#1083).
     *
     * @param  array<string, mixed>  $claim
     */
    public function ofCustomer(array $claim, ScriptContent $script): ?Appointment
    {
        $id = $claim['appointment_id'] ?? null;
        $appointment = is_string($id) && Str::isUuid($id) ? Appointment::query()->whereKey($id)->first() : null;

        return $appointment !== null && $script->personId !== null && $this->jobs->ofPerson($script->personId, $appointment->job_id) !== null ? $appointment : null;
    }
}
