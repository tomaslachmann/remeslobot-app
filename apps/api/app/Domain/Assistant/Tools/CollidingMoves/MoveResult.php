<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Actions\RecordAppointmentMoves;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Co výsledek zápisu řekne Báře o kartě přesunů z {@see CollidingMoves} (#1611): fakta, ze kterých řemeslníkovi odpoví.
 * Karta má tři stavy a každý svoje znění, která se nemíchají:
 *
 * - čeká na řemeslníka ({@see self::waiting()}): přesun je jen navržený, nic neodešlo a rozhodnutí je na něm;
 * - vyřídila ji dohoda o termínech ({@see self::settled()}): jen to, co se skutečně stalo (review #2326 kolo 8 S1), hotová
 *   věc v minulém čase: komu jaký čas Bára navrhla, v noci kdy zprávy odejdou, komu nic neodešlo a proč (zakladatel
 *   24. 12. 2026: „Odeslat hned při zápisu (Doporučeno)“). Dokud výsledek není, neříká, že je hotovo. Nic o schvalování
 *   ani id karty;
 * - dopočítá ji další zápis téže odpovědi ({@see self::held()}).
 *
 * Dvě živé zkoušky 24. 12. 2026: výsledek s dohodou napřed začínal stejnou větou jako čekající karta, potom mluvil
 * v budoucím čase („píšu sama… Zprávy odejdou hned po téhle odpovědi“), a Bára se ve 3 ze 4 běžných případů ptala, jestli
 * má zákazníkům napsat, nebo tvrdila, že nic nenavrhla. O schvalování nemluví žádné znění (zakladatel 9. 12. 2026: Bára
 * mluví o výsledku). TODO(#746): texty pro model bez evalu.
 *
 * @phpstan-type Moved array{moved: list<array{appointment_id: string}>, skipped: list<array{appointment_id: string, reason: string}>, messages_at_unix: int|null}
 */
final readonly class MoveResult
{
    /** Karta čeká na řemeslníka; `%s` je dovětek, když nahrazuje dřívější návrh. */
    private const string PROPOSED = ' Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo%s. ';

    private const string PROPOSED_BEFORE = ' Přesun už je navržený: ';

    /** Karta čeká, protože o některém zákazníkovi řekl řemeslník něco sám; co, stojí v řádku jeho termínu ({@see WaitingMoves::row()}). */
    private const string SPOKEN = ' Nikomu z nich sama nepíšu a celý přesun čeká na jeho ano, protože o některém z těch zákazníků nebo o jeho termínu řekl řemeslník něco sám; co, stojí u toho termínu. Pouhé ano pošle nový čas i těm, o kterých něco řekl.';

    /**
     * Karta s víc termíny je jeden návrh: na jeho ano čekají všechny, ne jen zákazník, o kterém něco řekl. V živé zkoušce
     * 24. 12. 2026 Bára řekla, že na ano čeká jen jmenovaný (P1), a kvůli jednomu termínu stáhla návrh všem (M1). `%d` je počet.
     */
    private const string TOGETHER = ' Je to jeden návrh pro všechny tyhle termíny dohromady (celkem %d): jeho ano ho pošle každému z těch zákazníků, bez něj nedostane nic nikdo. Když se do té doby některý termín změní nebo zruší, nebo jeho navržený čas někdo zabere, přeskočí se jen ten a ostatním návrh po jeho ano odejde.';

    /** Karta čeká, protože se nepovedlo zjistit, jestli o některém zákazníkovi něco neřekl. */
    private const string UNSURE = ' Nikomu z nich sama nepíšu a celý přesun čeká na jeho ano: nepovedlo se mi ověřit, jestli o některém z těch zákazníků neřekl něco sám.';

    /** Komu návrh jde: všem, jejichž termíny do zapsaného času padají, nebo jen některým (review kolo 9 L1). */
    private const string TO_ALL = 'zákazníkům těchto termínů';

    private const string TO_SOME = 'některým z těchto zákazníků';

    /** Kartu vyřídila dohoda a zprávy odešly; `%s` je komu, za dvojtečkou řádky zákazníků, kterým se nový čas navrhl. */
    private const string WROTE = ' %s jsem podle dohody o termínech už napsala návrh nového času: ';

    /** Totéž mimo dobu zpráv; druhé `%s` je den a čas, kdy zprávy odejdou. */
    private const string WROTE_LATER = ' %s jsem podle dohody o termínech připravila zprávu s návrhem nového času, odejde %s (teď je mimo dobu, kdy zákazníkům píšu): ';

    /** Termíny, které se při provedení přeskočily; za dvojtečkou s důvodem. */
    private const string SKIPPED = ' Těmhle zákazníkům návrh neodešel: ';

    /** Neprošel žádný přesun; `%s` je důvod z provedení. */
    private const string FAILED = ' Návrh nového času jsem chtěla zákazníkům podle dohody o termínech poslat, ale nepovedlo se to: %s';

    /** Výsledek ještě není: nic hotového se netvrdí; `%s` je komu. */
    private const string SENDING = ' Návrh nového času %s podle dohody o termínech ještě posílám a nemusí se to povést: ';

    private const string TELL_SENDING = ' Řekni mu, že se to ještě dělá, a netvrď, že zprávy odešly. Jak to dopadlo, dostaneš jako nový vstup, až to doběhne.';

    /** Karta s dohodou nahradila návrh z dřívějšího zápisu téhož tahu: jeho časy už neplatí. */
    private const string INSTEAD = ' Místo časů z dřívějšího zápisu platí tyhle.';

    private const string HOLDS = ' Domluvené termíny platí, dokud zákazník nový nepotvrdí.';

    /** Návrh odešel ke všem termínům; `%s` je dovětek o čase odeslání, když zprávy čekají na ráno. */
    private const string TELL = ' Je to vyřízené: řekni mu, komu jsem jaký čas navrhla%s.';

    /** Některý termín zůstal bez návrhu: vyřízené to celé není. */
    private const string TELL_PARTLY = ' Řekni mu, komu jsem jaký čas navrhla%s.';

    /** Co s termíny, ke kterým návrh neodešel. */
    private const string ASK = ' O termínech bez návrhu rozhodne on: zeptej se ho, co s nimi.';

    /** Totéž dostane tah i jako výsledek karty od systému. */
    private const string ONCE = ' Totéž ti přijde i jako nový vstup, řekni mu to jen jednou.';

    private const string HELD = ' Přesun těchto termínů dopočítá další zápis z téhle odpovědi a jeho výsledek řekne, jak to dopadlo; zákazníkům zatím nic neodešlo: ';

    public function __construct(private Steps $steps) {}

    /**
     * Karta `$card` čeká na řemeslníka.
     *
     * @param  string  $left  věta o termínech, které na kartu nejdou
     * @param  bool  $replaces  karta nahradila dřívější návrh
     * @param  array<int, string>|null  $spoken  o kterých termínech řekl něco sám ({@see SpokenAbout\SpokenAbout::of()}); `null`, když čeká z jiného důvodu
     */
    public function waiting(ToolOutcome $recorded, Proposal $card, Timezone $timezone, string $left = '', bool $replaces = false, ?array $spoken = null): ToolOutcome
    {
        $count = count(WaitingMoves::itemsOf([$card]));
        $why = match (true) {
            $spoken === null => '',
            $spoken === [] => self::UNSURE,
            default => self::SPOKEN,
        };

        return $recorded->saying($recorded->text.sprintf(self::PROPOSED, $replaces ? '; nahrazuje dřívější návrh' : '').self::rows($card, $timezone).($count > 1 ? sprintf(self::TOGETHER, $count) : '').$left.$why.CollidingMoves::CHOOSE)->waitingCard($card->id);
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
     * Kartu `$card` vyřídila dohoda: co se s ní skutečně stalo. Kdo dostal nový čas, kdo ne a proč, i kdy zprávy odejdou, je
     * v záznamu provedení ({@see RecordAppointmentMoves}), ne v tom, co karta navrhovala. Karta bez výsledku se ještě provádí.
     */
    public function settled(ToolOutcome $recorded, Proposal $card, Timezone $timezone, string $left = '', bool $replaces = false): ToolOutcome
    {
        /** @var Moved|null $data */
        $data = CompanyContext::run($card->company_id, fn (): ?array => $this->steps->commandData($card->company_id, $card->id));
        $reason = CompanyContext::run($card->company_id, fn (): ?string => FailedSteps::reason($this->steps->discardedResult($card->id)));

        return $recorded->saying($recorded->text.match (true) {
            $data !== null => self::wrote($data, $card, $timezone, $left, $replaces),
            $card->outcome === SettlementOutcome::Failed => sprintf(self::FAILED, $reason ?? MoveAppointmentsCommand::NOT_MOVED).$left.self::ASK.self::ONCE,
            default => sprintf(self::SENDING, $left === '' ? self::TO_ALL : self::TO_SOME).self::rows($card, $timezone).($replaces ? self::INSTEAD : '').$left.($left === '' ? '' : self::ASK).self::TELL_SENDING,
        });
    }

    /**
     * Provedené přesuny karty `$card` podle dat jejího záznamu `$data`.
     *
     * @param  Moved  $data
     */
    private static function wrote(array $data, Proposal $card, Timezone $timezone, string $left, bool $replaces): string
    {
        $reasons = array_column($data['skipped'], 'reason', 'appointment_id');
        $sent = $skipped = [];
        foreach (WaitingMoves::itemsOf([$card]) as $item) {
            $reason = is_string($id = data_get($item, 'propose.appointment_id')) ? $reasons[$id] ?? null : null;
            if ($reason === null) {
                $sent[] = WaitingMoves::row($item, $timezone, sent: true);
            } else {
                $skipped[] = implode(', ', WaitingMoves::appointment($item, $timezone)).": {$reason}";
            }
        }
        $at = $data['messages_at_unix'];
        $when = $at === null ? '' : ' a kdy zprávy odejdou';
        $all = $skipped === [] && $left === '';
        $whom = Str::ucfirst($all ? self::TO_ALL : self::TO_SOME);

        return ($at === null ? sprintf(self::WROTE, $whom) : sprintf(self::WROTE_LATER, $whom, SpokenTime::on(CarbonImmutable::createFromTimestampUTC($at), $timezone)))
            .implode(' ', $sent).($replaces ? self::INSTEAD : '').self::HOLDS
            .($skipped === [] ? '' : self::SKIPPED.implode(' ', $skipped)).$left
            .sprintf($all ? self::TELL : self::TELL_PARTLY, $when).($all ? '' : self::ASK).self::ONCE;
    }

    private static function rows(Proposal $card, Timezone $timezone): string
    {
        return implode(' ', array_map(fn (array $item): string => WaitingMoves::row($item, $timezone), WaitingMoves::itemsOf([$card])));
    }
}
