<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\InitiatedMessage\Writing\OwnTextRuling;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rules\Authorization\Reason;
use LogicException;

/**
 * Zákazy, kvůli kterým Bára z rozhovoru s řemeslníkem zákazníkovi nepíše: „mluvím jen já“, zákaz kontaktu a dohoda
 * „nikdy nezahajuj“. Jedna definice pro vlastní zprávu ({@see TradesmanWriting}) i pro nástroje termínů, jejichž zpráva
 * je taky Bářina ({@see OfferAppointmentTool}, {@see RescheduleAppointmentTool}, {@see CancelAppointmentTool}; zakladatel
 * 21. 12. 2026: „Ano, vše Bářino (Doporučeno)“). Platí při volání, ještě než cokoli vznikne: zpráva neodejde, karta ani
 * úkon nevzniknou a Bára řemeslníkovi řekne proč (zakladatel 17. 12. 2026: „Nic, řekne Vám to (Doporučeno)“; zákaz se
 * ruší změnou pravidla, ne schválením karty). Výjimkou je zrušení termínu: proběhne bez zprávy a u zákazu řemeslníka se
 * ho Bára po zrušení zeptá, jestli má jedna zpráva o něm odejít (zakladatel 21. a 22. 12. 2026, {@see CancelAppointmentTool}).
 * Zákaz kontaktu má přednost jako v {@see CustomerStop::of()}: „nepište mi“ řekl zákazník ({@see SetContactRefusal} volá
 * jen jeho rozhovor a telefon), takže ho řemeslníkovo „ano“ nepustí. Pravidla sama nemá: ptá se {@see CustomerStop::silent()} a
 * {@see TradesmanStops::forbidden()}. Čte ve firmě tahu z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): texty pro model bez evalu.
 */
final readonly class CustomerBans
{
    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník: nastavil u něj „mluvím jen já“ a platí to, dokud to sám nevypne. Nic neodešlo. Řekni mu to: zákazníkovi může napsat sám.';

    public const string REFUSED = 'Zákazník sám požádal, abys mu nepsala, a změnit to může jen on, řemeslník ne. Nic neodešlo. Řekni to řemeslníkovi: zákazníkovi může napsat sám.';

    public const string NEVER = 'Podle dohody s řemeslníkem tomuhle zákazníkovi sama nepíšeš, nic neodešlo. Řekni mu to: zákazníkovi může napsat sám, nebo dohodu změnit.';

    /**
     * Kontaktní osoba zákazníka v režimu „mluvím jen já“ (#137, zakladatel 22. 12. 2026: „Platí i pro kontaktní osobu, vynutit
     * kódem (Doporučeno)“).
     */
    public const string SILENT_CONTACT = 'Tohle je kontaktní osoba zákazníka, se kterým mluví jen řemeslník: nastavil u něj „mluvím jen já“ a platí to i pro ni. Nic neodešlo. Řekni mu, že to necháváš na něm: napsat jí může sám.';

    /** Za {@see self::REFUSED} a {@see self::NEVER}, když zákaz patří zákazníkovi a zpráva jeho kontaktní osobě (zakladatel 23. 12. 2026). */
    public const string CONTACT_TOO = ' Platí to i pro jeho kontaktní osobu, které jsi teď psala.';

    /**
     * Zákaz platí jen u jedné ze zakázek zákazníka a zpráva zakázku nenese (ADR 0051, scénář 14): `%1$s` je věta dohody,
     * `%2$s` pro koho platí (zakázka).
     */
    public const string WHICH_JOB = 'Nic neodešlo: u jedné ze zakázek tohohle zákazníka platí dohoda „%1$s“ (platí pro: %2$s), podle které o ní sama nepíšeš, a z volání se nepozná, které zakázky se zpráva týká. Zeptej se řemeslníka, které zakázky se týká, a pak ji pošli znovu s job_id té zakázky; řemeslník ji pak uvidí se zněním a potvrdí.';

    /** Čí zákaz to je, když zpráva šla jeho kontaktní osobě. */
    public const string OWNER = ' Ten zákazník: %s, person_id: %s.';

    /**
     * Zákaz ke každému kódu ({@see CustomerStop::$reason}): text pro model a jestli ho řemeslník smí pro jednu zprávu
     * pustit (dal ho on), nebo ne (vyžádal si ho zákazník).
     */
    private const array BANS = [
        ClaimMessage::CONTACT_REFUSED => ['text' => self::REFUSED, 'releasable' => false],
        ClaimMessage::AGREEMENT_FORBIDS => ['text' => self::NEVER, 'releasable' => true],
        ClaimMessage::SILENT_MODE => ['text' => self::SILENT, 'releasable' => true],
    ];

    public function __construct(private TradesmanStops $stops) {}

    /**
     * Zákaz, kvůli kterému Bára zákazníkovi místnosti `$room` nepíše, nebo `null`: `text` pro model a `releasable`, jestli ho
     * smí řemeslník pro jednu zprávu pustit. `$jobId` je zakázka zprávy, ať drží
     * i „nikdy nezahajuj“ na jejím rozsahu (#260 b2). Téma tu není: zprávu nástrojů termínů drží zákaz na jakékoli téma
     * ({@see TradesmanStops::forbidden()}).
     *
     * @return array{text: string, releasable: bool}|null
     */
    public function of(string $room, ?string $jobId): ?array
    {
        $stop = $this->stop($room, [], $this->stops->forbidden($room, $jobId));

        return $stop === null ? null : self::ban($stop);
    }

    /**
     * Totéž pro vlastní text příjemci `$recipient` v místnosti `$room` (#137): drží ho i lidé z {@see StopPeople::ofText()},
     * a když zákaz patří zákazníkovi a zpráva jeho kontaktní osobě, text řekne, čí je. O zákazu z dohod rozhodlo
     * `$ruling` nad celým úkonem ({@see OwnTextAgreement::ruling()}), odkud jsou i lidé zprávy; text jmenuje dohody, které se u zprávy potkaly,
     * ať je Bára řemeslníkovi řekne (ADR 0051, scénáře 12 a 24), a u zákazu jen na některé zakázce se zeptá na rozsah
     * (scénář 14).
     */
    public function ofText(string $room, ?string $recipient, OwnTextRuling $ruling): ?string
    {
        [$decision, $also] = [$ruling->decision, $ruling->others];
        $stop = $this->stop($room, $also, $this->stops->refused($room, $also) ?? CustomerStop::forbidden($decision));
        if ($stop === null) {
            return null;
        }
        $reasons = app(AgreementReasons::class);
        $forbids = $decision->denial();
        if ($stop->reason === ClaimMessage::AGREEMENT_FORBIDS && $forbids !== null && $decision->asksScope()) {
            return sprintf(self::WHICH_JOB, $forbids->rule->sentence, $reasons->scope($forbids)).$reasons->met($decision, $forbids);
        }
        $agreements = $stop->reason === ClaimMessage::AGREEMENT_FORBIDS ? $reasons->met($decision) : '';
        $owner = $stop->personId === null || $recipient === null || $stop->personId === $recipient ? null : Person::query()->with('identifiers')->find($stop->personId);
        if ($owner === null) {
            return self::ban($stop)['text'].$agreements;
        }

        return ($stop->reason === ClaimMessage::SILENT_MODE ? self::SILENT_CONTACT : self::ban($stop)['text'].self::CONTACT_TOO)
            .sprintf(self::OWNER, $owner->shownName() ?? 'beze jména', $owner->id).$agreements;
    }

    /**
     * Dohoda řemeslníka, která vlastní text do místnosti `$room` drží jako jediná a kterou smí pro jednu zprávu pustit
     * (scénář 24), nebo `null`: zákaz kontaktu od zákazníka a „mluvím jen já“ mají přednost a karta je nepouští, u zákazu
     * jen na některé zakázce se Bára napřed zeptá, které zakázky se zpráva týká (scénář 14).
     */
    public function releasable(string $room, OwnTextRuling $ruling): ?Reason
    {
        $stop = $this->stop($room, $ruling->others, $this->stops->refused($room, $ruling->others) ?? CustomerStop::forbidden($ruling->decision));

        return $stop?->reason === ClaimMessage::AGREEMENT_FORBIDS && ! $ruling->decision->asksScope() ? $ruling->decision->denial() : null;
    }

    /** @param  list<string>  $also */
    private function stop(string $room, array $also, ?CustomerStop $forbidden): ?CustomerStop
    {
        return $forbidden?->reason === ClaimMessage::CONTACT_REFUSED ? $forbidden : CustomerStop::silent($room, allowedWhenSilent: false, also: $also) ?? $forbidden;
    }

    /** @return array{text: string, releasable: bool} */
    private static function ban(CustomerStop $stop): array
    {
        return self::BANS[$stop->reason] ?? throw new LogicException("Kód odmítnutí {$stop->reason} nemá text pro tah řemeslníka.");
    }
}
