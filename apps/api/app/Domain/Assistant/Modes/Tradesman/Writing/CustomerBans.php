<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Rooms\Outbound\CustomerStop;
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

    /** Zákaz řemeslníka „mluvím jen já“. */
    private const array SILENT_BAN = ['text' => self::SILENT, 'releasable' => true];

    /**
     * Zákaz ke každému kódu ({@see TradesmanStops::forbidden()}): text pro model a jestli ho řemeslník smí pro jednu zprávu
     * pustit (dal ho on), nebo ne (vyžádal si ho zákazník).
     */
    private const array BANS = [
        TradesmanStops::REFUSED => ['text' => self::REFUSED, 'releasable' => false],
        TradesmanStops::NEVER => ['text' => self::NEVER, 'releasable' => true],
    ];

    public function __construct(private TradesmanStops $stops) {}

    /**
     * Zákaz, kvůli kterému Bára zákazníkovi místnosti `$room` nepíše, nebo `null`: `text` pro model a `releasable`, jestli ho
     * smí řemeslník pro jednu zprávu pustit. `$jobId` je zakázka zprávy, ať drží
     * i „nikdy nezahajuj“ na jejím rozsahu (#260 b2). Téma tu není: vlastní text drží zákaz na jakékoli téma
     * ({@see CustomerStop::agreementTopic()}).
     *
     * @return array{text: string, releasable: bool}|null
     */
    public function of(string $room, ?string $jobId): ?array
    {
        $code = $this->stops->forbidden($room, $jobId);
        if ($code !== TradesmanStops::REFUSED && CustomerStop::silent($room, allowedWhenSilent: false) !== null) {
            return self::SILENT_BAN;
        }

        return $code === null ? null : self::BANS[$code] ?? throw new LogicException("Kód odmítnutí {$code} nemá text pro tah řemeslníka.");
    }
}
