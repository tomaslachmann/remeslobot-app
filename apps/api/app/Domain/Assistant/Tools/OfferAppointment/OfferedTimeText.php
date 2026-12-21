<?php

namespace App\Domain\Assistant\Tools\OfferAppointment;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Dictated\TimeOrigin;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessages;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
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
        ClaimText::EMPTY => 'Text zprávy je prázdný, nic se nepřipravilo. Napiš ho a zavolej nástroj znovu.',
        ClaimText::MALFORMED => 'Čas má v textu tvar {%1$s:1}. Nic se nepřipravilo, oprav text a zavolej nástroj znovu.',
        ClaimText::MISSING_ITEM => 'Čas je jen jeden, {%1$s:1}; jiné číslo není. Nic se nepřipravilo, oprav text a zavolej nástroj znovu.',
        ClaimText::NOT_FILLED => 'Čas je jen jeden, {%1$s:1}. Nic se nepřipravilo, oprav text a zavolej nástroj znovu.',
        ClaimText::UNUSED => 'Ve zprávě chybí čas: místo dne a hodiny dej do textu {%1$s:%2$d}. Nic se nepřipravilo, oprav text a zavolej nástroj znovu.',
        // Čas je v textu podruhé vedle místa (#1781); `%3$s` je fráze, kterou místo doplní.
        ClaimText::REPEATED_TIME => 'Den ani hodinu do textu nepiš, celé je to v {%1$s:1}: kód tam doplní „%3$s“. Nic se nepřipravilo: přepiš větu tak, aby v ní čas byl jen jako {%1$s:1} (bez dne, data, hodiny i předložky před ním), a zavolej nástroj znovu.',
    ];

    public function __construct(private ClaimKinds $kinds) {}

    /** Text z karty: čas začátku `$startsAt` v místě `{time:1}`, nebo `null` s porušením v `$violation`. */
    public static function card(string $draft, CarbonImmutable $startsAt, Timezone $timezone, ?string &$violation = null): ?string
    {
        $phrase = SpokenTime::on($startsAt, $timezone);
        // Den nebo hodinu napsanou vedle místa (čas by byl ve zprávě dvakrát, #1781) hlídá kontrakt sám.
        $text = new ClaimText($draft, [$phrase], self::KEY, self::WORDING, escapes: true);
        $violation = $text->violation();

        return $violation === null ? $text->rendered() : null;
    }

    /**
     * Návrh `$draft` s časem začátku `$startsAt` v místě `{time:1}` pro kontrolu proti jeho slovům: stejná fráze jako na
     * kartě ({@see self::card()}) a odkud čas je (`$origin`), aby kontrola čas od kódu nebrala jako slova Báry (#2064).
     */
    public static function filled(string $draft, CarbonImmutable $startsAt, Timezone $timezone, TimeOrigin $origin): FilledTime
    {
        return new FilledTime($draft, '{'.self::KEY.':1}', SpokenTime::on($startsAt, $timezone), $origin);
    }

    /**
     * Návrh `$draft` a text `$text` karty (hotový {@see self::card()}) první zprávy člena `$userId` člověku v místnosti
     * `$roomId` s podpisem na konci (#1973, {@see FirstContact::signed()}): podpis je součást návrhu, takže ho kontrola
     * před odesláním ({@see self::refusal()}) vyrenderuje stejně, a řemeslník ho vidí na kartě. Složené závorky podpisu
     * (jméno firmy „Novák {s.r.o.}“) jsou v návrhu doslovné ({@see ClaimText::escape()}). Text další zprávy se nemění.
     *
     * @return array{string, string} návrh a text s podpisem
     */
    public static function signed(string $roomId, ?string $userId, string $draft, string $text): array
    {
        $signed = app(FirstContact::class)->signed($roomId, $userId, $text);

        return [$draft.ClaimText::escape(substr($signed, strlen($text))), $signed];
    }

    public function refusal(string $companyId, string $roomId, string $jobId, CarbonImmutable $startsAt, string $draft, string $text): ?string
    {
        return CompanyContext::run($companyId, function () use ($roomId, $jobId, $startsAt, $draft, $text): ?string {
            $held = Appointment::query()->where('job_id', $jobId)->where('state', AppointmentState::AwaitingCustomer->value)->get()
                ->first(fn (Appointment $appointment): bool => $appointment->startsAt()->equalTo($startsAt));
            $claim = ['kind' => AppointmentClaim::NAME, 'appointment_id' => $held?->id];
            $phrase = $held === null ? null
                : $this->kinds->onSide(AppointmentClaim::NAME, tradesman: false)?->phrase($claim, new ScriptContent([], [], [], [], [], RoomCustomer::of($roomId)));
            $rendered = new ClaimText($draft, [$phrase], self::KEY, self::WORDING, escapes: true);

            return $phrase !== null && $rendered->violation() === null && $rendered->rendered() === $text ? null : ReplyClaims::CHANGED;
        });
    }
}
