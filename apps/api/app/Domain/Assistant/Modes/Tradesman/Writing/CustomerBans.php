<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\InitiatedMessage\Writing\LiftableBan;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\WriteCustomer\About\MessageJob;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use LogicException;

/**
 * Zákazy, kvůli kterým Bára z rozhovoru s řemeslníkem zákazníkovi nepíše: „mluvím jen já“, zákaz kontaktu a dohoda
 * „nikdy nezahajuj“. Jedna definice pro vlastní zprávu ({@see TradesmanWriting}) i pro nástroje termínů, jejichž zpráva
 * je taky Bářina ({@see OfferAppointmentTool}, {@see RescheduleAppointmentTool}, {@see CancelAppointmentTool}; zakladatel
 * 21. 12. 2026: „Ano, vše Bářino (Doporučeno)“). Platí při volání, ještě než cokoli vznikne: zpráva neodejde, karta ani
 * úkon nevzniknou a Bára řemeslníkovi řekne proč (zakladatel 17. 12. 2026: „Nic, řekne Vám to (Doporučeno)“; zákaz se
 * ruší změnou pravidla, ne schválením karty). Výjimkou je zrušení termínu: proběhne bez zprávy a u zákazu řemeslníka se
 * ho Bára po zrušení zeptá, jestli má jedna zpráva o něm odejít (zakladatel 21. a 22. 12. 2026, {@see CancelAppointmentTool}),
 * a vlastní text na výslovný pokyn proti vlastní dohodě: jestli má odejít jen ten, se zeptá karta ({@see liftable()}, #2537).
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
     * Zákaz jen na zakázce, která se zprávy týkat může (scénář 14, #2537): `%1$s` je věta dohody, `%2$s` otevřené zakázky
     * ({@see MessageJob::choices()}).
     */
    public const string WHICH_JOB = 'Nic neodešlo: u jedné ze zakázek tohohle zákazníka platí dohoda „%1$s“, podle které o ní sama nepíšeš, a z volání se nepozná, které zakázky se zpráva týká. Zeptej se řemeslníka, které zakázky se týká (%2$s), a pak ji pošli znovu s job_id té zakázky; řemeslník ji pak uvidí se zněním a potvrdí.';

    public const string ASKS = 'U téhle zprávy chce být řemeslník podle dohody napřed dotázán, nic neodešlo. Řekni mu to a zeptej se, jestli ji máš poslat.';

    /**
     * Kontaktní osoba zákazníka v režimu „mluvím jen já“ (#137, zakladatel 22. 12. 2026: „Platí i pro kontaktní osobu, vynutit
     * kódem (Doporučeno)“).
     */
    public const string SILENT_CONTACT = 'Tohle je kontaktní osoba zákazníka, se kterým mluví jen řemeslník: nastavil u něj „mluvím jen já“ a platí to i pro ni. Nic neodešlo. Řekni mu, že to necháváš na něm: napsat jí může sám.';

    /** Za {@see self::REFUSED} a {@see self::NEVER}, když zákaz patří zákazníkovi a zpráva jeho kontaktní osobě (zakladatel 23. 12. 2026). */
    public const string CONTACT_TOO = ' Platí to i pro jeho kontaktní osobu, které jsi teď psala.';

    /** Čí zákaz to je, když zpráva šla jeho kontaktní osobě. */
    public const string OWNER = ' Ten zákazník: %s, person_id: %s.';

    /**
     * Zákaz ke každému kódu ({@see CustomerStop::$reason}): text pro model a jestli ho řemeslník smí pro jednu zprávu
     * pustit (dal ho on), nebo ne (vyžádal si ho zákazník).
     */
    private const array BANS = [
        ClaimMessage::CONTACT_REFUSED => ['text' => self::REFUSED, 'releasable' => false],
        ClaimMessage::AGREEMENT_FORBIDS => ['text' => self::NEVER, 'releasable' => true],
        ClaimMessage::AGREEMENT_ASKS => ['text' => self::ASKS, 'releasable' => true],
        ClaimMessage::SILENT_MODE => ['text' => self::SILENT, 'releasable' => true],
    ];

    public function __construct(private TradesmanStops $stops) {}

    /**
     * Zákaz, kvůli kterému Bára zákazníkovi místnosti `$room` nepíše, nebo `null`: `text` pro model a `releasable`, jestli ho
     * smí řemeslník pro jednu zprávu pustit. `$jobId` je zakázka zprávy, ať drží
     * i „nikdy nezahajuj“ na jejím rozsahu (#260 b2). Téma tu není: vlastní text drží zákaz na jakékoli téma
     * ({@see CustomerStop::agreement()}).
     *
     * @return array{text: string, releasable: bool}|null
     */
    public function of(string $room, ?string $jobId): ?array
    {
        $stop = $this->stop($room, $jobId, []);

        return $stop === null ? null : self::ban($stop);
    }

    /**
     * Totéž pro vlastní text příjemci `$recipient` v místnosti `$room` (#137): drží ho i lidé z {@see StopPeople::ofText()},
     * a když zákaz patří zákazníkovi a zpráva jeho kontaktní osobě, text řekne, čí je.
     */
    public function ofText(string $room, ?string $recipient, ?string $jobId): ?string
    {
        $stop = $this->textStop($room, $recipient, $jobId);

        return $stop === null ? null : self::textBan($stop, $recipient);
    }

    /**
     * Dohoda „nikdy nezahajuj“, kterou smí řemeslník pro jednu vlastní zprávu pustit (scénář 24), nebo `null`. Zákaz kontaktu
     * a „mluvím jen já“ mají přednost a karta je nepustí. Ani zákaz jen na zakázce, u které se neví, jestli se jí zpráva
     * týká (scénář 14): dohoda o celém zákazníkovi nemluví.
     */
    public function liftable(string $room, ?string $recipient, ?string $jobId): ?LiftableBan
    {
        $stop = $this->textStop($room, $recipient, $jobId);

        return $stop?->reason === ClaimMessage::AGREEMENT_FORBIDS && $stop->sentence !== null && ! $stop->possible
            ? new LiftableBan($stop->sentence, self::textBan($stop, $recipient)) : null;
    }

    private function textStop(string $room, ?string $recipient, ?string $jobId): ?CustomerStop
    {
        return $this->stop($room, $jobId, app(StopPeople::class)->ofText($room, app(ContactThread::class)->inputOf($room, $recipient)));
    }

    /** Text pro model k zákazu `$stop` u vlastního textu příjemci `$recipient`. */
    private static function textBan(CustomerStop $stop, ?string $recipient): string
    {
        if ($stop->possible) {
            return sprintf(self::WHICH_JOB, $stop->sentence, app(MessageJob::class)->choices($recipient));
        }
        $owner = $stop->personId === null || $recipient === null || $stop->personId === $recipient ? null : Person::query()->with('identifiers')->find($stop->personId);
        if ($owner === null) {
            return self::ban($stop)['text'];
        }

        return ($stop->reason === ClaimMessage::SILENT_MODE ? self::SILENT_CONTACT : self::ban($stop)['text'].self::CONTACT_TOO)
            .sprintf(self::OWNER, $owner->shownName() ?? 'beze jména', $owner->id);
    }

    /** @param  list<string>  $also */
    private function stop(string $room, ?string $jobId, array $also): ?CustomerStop
    {
        $forbidden = $this->stops->forbidden($room, $jobId, $also);

        return $forbidden?->reason === ClaimMessage::CONTACT_REFUSED ? $forbidden : CustomerStop::silent($room, allowedWhenSilent: false, also: $also) ?? $forbidden;
    }

    /** @return array{text: string, releasable: bool} */
    private static function ban(CustomerStop $stop): array
    {
        return self::BANS[$stop->reason] ?? throw new LogicException("Kód odmítnutí {$stop->reason} nemá text pro tah řemeslníka.");
    }
}
