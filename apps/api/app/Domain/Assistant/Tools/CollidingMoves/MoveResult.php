<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Co výsledek zápisu řekne Báře o kartě přesunů z {@see CollidingMoves} (#1611): fakta, ze kterých řemeslníkovi odpoví.
 * Karta má tři stavy a každý svoje znění, která se nemíchají:
 *
 * - čeká na řemeslníka ({@see self::waiting()}): přesun je jen navržený, nic neodešlo a rozhodnutí je na něm;
 * - vyřídila ji dohoda o termínech ({@see self::wrote()}): hotová věc v minulém čase, komu jaký čas Bára navrhla
 *   a v noci kdy zprávy odejdou (zakladatel 24. 12. 2026: „Odeslat hned při zápisu (Doporučeno)“). Nic o schvalování,
 *   žádné id karty, nic, na co by se měla ptát;
 * - dopočítá ji další zápis téže odpovědi ({@see self::held()}).
 *
 * Dvě živé zkoušky 24. 12. 2026: výsledek s dohodou napřed začínal stejnou větou jako čekající karta, potom mluvil
 * v budoucím čase („píšu sama… Zprávy odejdou hned po téhle odpovědi“), a Bára se ve 3 ze 4 běžných případů ptala, jestli
 * má zákazníkům napsat, nebo tvrdila, že nic nenavrhla. O schvalování nemluví žádné znění (zakladatel 9. 12. 2026: Bára
 * mluví o výsledku). TODO(#746): texty pro model bez evalu.
 */
final readonly class MoveResult
{
    /** Karta čeká na řemeslníka; `%s` je dovětek, když nahrazuje dřívější návrh. */
    private const string PROPOSED = ' Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo%s. ';

    private const string PROPOSED_BEFORE = ' Přesun už je navržený: ';

    /** Karta čeká, protože o některém zákazníkovi řekl řemeslník něco sám; `%s` jsou jména od kódu. */
    private const string SPOKEN = ' Nikomu z nich sama nepíšu a celý přesun čeká na jeho ano, protože o některém z těch zákazníků nebo o jeho termínu řekl řemeslník něco sám. Řekl to o: %s.';

    /** Karta čeká, protože se nepovedlo zjistit, jestli o některém zákazníkovi něco neřekl. */
    private const string UNSURE = ' Nikomu z nich sama nepíšu a celý přesun čeká na jeho ano: nepovedlo se mi ověřit, jestli o některém z těch zákazníků neřekl něco sám.';

    /** Kartu vyřídila dohoda; za dvojtečkou řádky zákazníků. */
    private const string WROTE = ' Zákazníkům těchto termínů jsem podle dohody o termínech už napsala návrh nového času: ';

    /** Totéž mimo dobu zpráv; `%s` je den a čas, kdy zprávy odejdou. */
    private const string WROTE_LATER = ' Zákazníkům těchto termínů jsem podle dohody o termínech připravila zprávu s návrhem nového času, odejde %s (teď je mimo dobu, kdy zákazníkům píšu): ';

    /** Karta s dohodou nahradila návrh z dřívějšího zápisu téhož tahu: jeho časy už neplatí. */
    private const string INSTEAD = ' Místo časů z dřívějšího zápisu platí tyhle.';

    /** `%s` je dovětek o čase odeslání, když zprávy čekají na ráno. */
    private const string TELL = ' Domluvené termíny platí, dokud zákazník nový nepotvrdí. Je to vyřízené: řekni mu, komu jsem jaký čas navrhla%s.';

    private const string HELD = ' Přesun těchto termínů dopočítá další zápis z téhle odpovědi a jeho výsledek řekne, jak to dopadlo; zákazníkům zatím nic neodešlo: ';

    /**
     * Karta `$card` čeká na řemeslníka.
     *
     * @param  string  $left  věta o termínech, které na kartu nejdou
     * @param  bool  $replaces  karta nahradila dřívější návrh
     * @param  list<string>|null  $spoken  o kom řekl něco sám ({@see SpokenAbout\SpokenAbout::of()}); `null`, když čeká z jiného důvodu
     */
    public function waiting(ToolOutcome $recorded, Proposal $card, Timezone $timezone, string $left = '', bool $replaces = false, ?array $spoken = null): ToolOutcome
    {
        $why = match (true) {
            $spoken === null => '',
            $spoken === [] => self::UNSURE,
            default => sprintf(self::SPOKEN, implode(', ', $spoken)),
        };

        return $recorded->saying($recorded->text.sprintf(self::PROPOSED, $replaces ? '; nahrazuje dřívější návrh' : '').self::rows($card, $timezone).$left.$why.CollidingMoves::CHOOSE)->waitingCard($card->id);
    }

    /** Kartu `$card` založilo už dřívější volání téhož zápisu a čeká na řemeslníka dál. */
    public function proposedBefore(ToolOutcome $recorded, Proposal $card): ToolOutcome
    {
        return $recorded->saying($recorded->text.self::PROPOSED_BEFORE.(is_string($text = $card->payload['text'] ?? null) ? $text : '').CollidingMoves::CHOOSE)->waitingCard($card->id);
    }

    /** Kartu `$card` dopočítá další zápis téže odpovědi. */
    public function held(ToolOutcome $recorded, Proposal $card, Timezone $timezone, string $left = ''): ToolOutcome
    {
        return $recorded->saying($recorded->text.self::HELD.self::rows($card, $timezone).$left);
    }

    /**
     * Kartu `$card` vyřídila dohoda: komu jaký čas Bára navrhla. V noci zprávy čekají na ráno; čas odeslání má jednu
     * definici s příkazem karty ({@see MoveAppointmentsCommand::messagesAt()}).
     */
    public function wrote(ToolOutcome $recorded, Proposal $card, Timezone $timezone, string $left = '', bool $replaces = false): ToolOutcome
    {
        $at = CompanyContext::run($card->company_id, fn (): ?CarbonImmutable => MoveAppointmentsCommand::messagesAt($card->company_id));
        $wrote = $at === null ? self::WROTE : sprintf(self::WROTE_LATER, SpokenTime::on($at, $timezone));

        return $recorded->saying($recorded->text.$wrote.self::rows($card, $timezone, sent: true).($replaces ? self::INSTEAD : '').$left.sprintf(self::TELL, $at === null ? '' : ' a kdy zprávy odejdou'));
    }

    private static function rows(Proposal $card, Timezone $timezone, bool $sent = false): string
    {
        return implode(' ', array_map(fn (array $item): string => WaitingMoves::row($item, $timezone, $sent), WaitingMoves::itemsOf([$card])));
    }
}
