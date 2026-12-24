<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Co výsledek zápisu řekne Báře o kartě přesunů z {@see CollidingMoves} (#1611): fakta, ze kterých řemeslníkovi odpoví.
 * Karta má dva stavy a každý svoje znění, které se nemíchají:
 *
 * - čeká na řemeslníka: přesun je jen navržený, nic neodešlo a rozhodnutí je na něm ({@see CollidingMoves::CHOOSE});
 * - po odpovědi ji vyřídí dohoda o termínech ({@see MovesByAgreement::afterAnswer()}): Bára zákazníkům píše sama, komu,
 *   jaký čas a kdy zprávy odejdou, a na jeho ano se nečeká.
 *
 * Druhá živá zkouška 24. 12. 2026: výsledek s dohodou začínal stejnou větou jako čekající karta („Navrhla jsem přesun,
 * zatím se nic nezměnilo a zákazníkům nic neodešlo“) a Bára se ve 4 z 5 běžných případů zeptala „Mám jim napsat?“, i když
 * zprávy po její odpovědi odešly. Znění s dohodou proto o návrhu ani o čekání nemluví. O schvalování nemluví žádné
 * (zakladatel 9. 12. 2026: Bára mluví o výsledku). TODO(#746): texty pro model bez evalu.
 */
final readonly class MoveResult
{
    /** Karta čeká na řemeslníka; `%s` je dovětek, když nahrazuje dřívější návrh. */
    private const string PROPOSED = ' Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo%s. ';

    private const string PROPOSED_BEFORE = ' Přesun už je navržený: ';

    /** Kartu po odpovědi vyřídí dohoda: za dvojtečkou řádky zákazníků. */
    private const string WRITES = ' Zákazníkům těchto termínů o přesunu podle dohody o termínech píšu sama, na ano řemeslníka se nečeká: ';

    /** Karta s dohodou nahradila návrh z dřívějšího zápisu téhož tahu: jeho časy už neplatí. */
    private const string INSTEAD = ' Místo časů z dřívějšího zápisu platí tyhle.';

    private const string SENT_AFTER_ANSWER = ' Zprávy odejdou hned po téhle odpovědi.';

    /** `%s` je den a čas, kdy zprávy odejdou. */
    private const string SENT_LATER = ' Zprávy odejdou %s, teď je mimo dobu, kdy zákazníkům píšu.';

    private const string TELL = ' Domluvené termíny platí, dokud zákazník nový nepotvrdí. Řekni mu, komu a jaký čas píšu a kdy zprávy odejdou. Kdybys v tomhle tahu ještě některý termín zapsala, nabídla, přesunula nebo zrušila nebo zákazníkovi napsala něco dalšího, neodejde nic a počká to na jeho ano.';

    public function __construct(private MovesByAgreement $agreement) {}

    /**
     * Výsledek zápisu `$recorded` s kartou `$card`, která teď čeká: buď je rozhodnutí na řemeslníkovi, nebo ji po odpovědi
     * vyřídí dohoda a Bára už teď ví, komu a jaký čas píše a kdy to odejde.
     *
     * @param  bool  $tradesmanDecides  o kartě rozhoduje jen řemeslník, dohoda ji nevyřídí
     * @param  string  $left  věta o termínech, které na kartu nejdou
     * @param  bool  $replaces  karta nahradila dřívější návrh
     * @param  bool  $repeated  kartu založilo už dřívější volání téhož zápisu
     */
    public function of(ToolRun $run, ToolOutcome $recorded, Proposal $card, bool $tradesmanDecides, Timezone $timezone, string $left = '', bool $replaces = false, bool $repeated = false): ToolOutcome
    {
        $rows = implode(' ', array_map(fn (array $item): string => WaitingMoves::row($item, $timezone), WaitingMoves::itemsOf([$card])));
        if ($tradesmanDecides || $this->agreement->touched($run->turn, $run->laterTools) || ! $this->agreement->allows($run, $card->id)) {
            $proposed = $repeated ? self::PROPOSED_BEFORE.(is_string($text = $card->payload['text'] ?? null) ? $text : '') : sprintf(self::PROPOSED, $replaces ? '; nahrazuje dřívější návrh' : '').$rows;

            return $recorded->saying($recorded->text.$proposed.$left.CollidingMoves::CHOOSE)->waitingCard($card->id);
        }
        // V noci zprávy čekají na ráno: čas odeslání zná už zápis, stejně jako potom příkaz karty.
        $at = CompanyContext::run($run->turn->companyId, fn (): ?CarbonImmutable => MoveAppointmentsCommand::messagesAt($run->turn->companyId));

        return $recorded->saying($recorded->text.self::WRITES.$rows.($replaces ? self::INSTEAD : '').$left.($at === null ? self::SENT_AFTER_ANSWER : sprintf(self::SENT_LATER, SpokenTime::on($at, $timezone))).self::TELL);
    }
}
