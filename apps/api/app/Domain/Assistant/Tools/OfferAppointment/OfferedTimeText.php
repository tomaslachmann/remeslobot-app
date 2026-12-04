<?php

namespace App\Domain\Assistant\Tools\OfferAppointment;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Text zprávy s nabídnutým časem (#1599): Bára ho píše se zástupným místem `{time:1}` a čas do něj doplní kód
 * kontraktem zástupných míst ({@see ClaimText}), na kartě i před odesláním. Na kartě termín ještě není, čas je fráze
 * začátku nabízeného času; před odesláním je to fráze tvrzení `appointment` ({@see AppointmentClaim}) o termínu,
 * který řetěz podržel. Obojí je {@see SpokenTime::on()} začátku, takže schválený text vyjde stejně, jen když termín
 * pořád čas drží a čeká na zákazníka místnosti ({@see OfferedTimeMessages}).
 */
final readonly class OfferedTimeText implements OfferedTimeMessages
{
    /** Klíč zástupného místa času; místo je jediné. */
    public const string KEY = 'time';

    /** Porušení kontraktu slovy pro model; `%1$s` je klíč místa, `%2$d` číslo. */
    private const array WORDING = [
        ClaimText::EMPTY => 'Text zprávy je prázdný, karta nevznikla. Napiš ho a zavolej nástroj znovu.',
        ClaimText::MALFORMED => 'Čas má v textu tvar {%1$s:1}. Karta nevznikla, oprav text a zavolej nástroj znovu.',
        ClaimText::MISSING_ITEM => 'Čas je jen jeden, {%1$s:1}; jiné číslo karta nezná. Karta nevznikla, oprav text a zavolej nástroj znovu.',
        ClaimText::NOT_FILLED => 'Čas je jen jeden, {%1$s:1}. Karta nevznikla, oprav text a zavolej nástroj znovu.',
        ClaimText::UNUSED => 'Ve zprávě chybí čas: místo dne a hodiny dej do textu {%1$s:%2$d}. Karta nevznikla, oprav text a zavolej nástroj znovu.',
    ];

    /** Čas je v textu podruhé vedle místa `{time:1}`; `%s` je fráze, kterou místo doplní. */
    public const string TIME_TWICE = 'Den ani hodinu do textu nepiš, celé je to v {'.self::KEY.':1}: kód tam doplní „%s“. Karta nevznikla: přepiš větu tak, aby v ní čas byl jen jako {'.self::KEY.':1} (bez dne, data, hodiny i předložky před ním), a zavolej nástroj znovu.';

    public function __construct(private ClaimKinds $kinds) {}

    /** Text z karty: čas začátku `$startsAt` v místě `{time:1}`, nebo `null` s porušením v `$violation`. */
    public static function card(string $draft, CarbonImmutable $startsAt, Timezone $timezone, ?string &$violation = null): ?string
    {
        $phrase = SpokenTime::on($startsAt, $timezone);
        $text = new ClaimText($draft, [$phrase], self::KEY, self::WORDING);
        $violation = $text->violation() ?? (self::repeats($draft, $phrase) ? sprintf(self::TIME_TWICE, $phrase) : null);

        return $violation === null ? $text->rendered() : null;
    }

    /**
     * Píše text den nebo hodinu sám vedle místa `{time:1}`? Zpráva by čas nesla dvakrát („v pátek 11. prosince
     * v v pátek 11. prosince v 9:00“; živé ověření 4. 12. 2026). Slova, která den a hodinu nesou, bere kód z téže
     * fráze, kterou do místa doplní, a hledá je v textu mimo místo: nic nečte z jazyka, porovnává vlastní výstup.
     * Předložky a jednociferný den („v“, „ve“, „2.“) jsou moc krátké na to, aby něco říkaly, a vynechávají se.
     */
    private static function repeats(string $draft, string $phrase): bool
    {
        $outside = mb_strtolower(str_replace('{'.self::KEY.':1}', ' ', $draft));

        return array_any(explode(' ', mb_strtolower($phrase)), fn (string $word): bool => mb_strlen($word) > 2 && str_contains($outside, $word));
    }

    public function refusal(string $companyId, string $roomId, string $jobId, CarbonImmutable $startsAt, string $draft, string $text): ?string
    {
        return CompanyContext::run($companyId, function () use ($roomId, $jobId, $startsAt, $draft, $text): ?string {
            $held = Appointment::query()->where('job_id', $jobId)->where('state', AppointmentState::AwaitingCustomer->value)->get()
                ->first(fn (Appointment $appointment): bool => $appointment->startsAt()->equalTo($startsAt));
            $claim = ['kind' => AppointmentClaim::NAME, 'appointment_id' => $held?->id];
            $phrase = $held === null ? null
                : $this->kinds->onSide(AppointmentClaim::NAME, tradesman: false)?->phrase($claim, new ScriptContent([], [], [], [], [], RoomCustomer::of($roomId)));
            $rendered = new ClaimText($draft, [$phrase], self::KEY, self::WORDING);

            return $phrase !== null && $rendered->violation() === null && $rendered->rendered() === $text ? null : ReplyClaims::CHANGED;
        });
    }
}
