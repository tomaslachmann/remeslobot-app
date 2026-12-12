<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\CalendarFit;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSide;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides\CollisionSides;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use LogicException;

/**
 * Řešení srážky dvou čekajících termínů, jak ho zvolil model (#352, D1 a D7): termín `$winner` dostane sporný
 * čas a druhý (`$loser`) buď dostane nabídku jiného času `$offer`, nebo o čas přijde. Kód hlídá jen, že jde
 * o skutečnou srážku dvou čekajících termínů, že nabízený čas nedrží jiný čekající termín a že ho Hlídač (je to Bára,
 * zakladatel 11. 12. 2026: „watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“) nabízí stejnou
 * kontrolou jako každý čas od Báry ({@see OfferedTimes}: z kalendáře, mimo obsazení a nepřítomnost, s lhůtou, #1709).
 * Krok nabídky nese, že čas vybrala Bára (`chosen_by`), takže ho po souhlasu řemeslníka akce ověří znovu touž kontrolou.
 * Co je nejlepší, rozhoduje model. Pořadí kroků (D7) je takové, aby selhání pozdějšího kroku nikoho nenechalo bez termínu
 * i bez nabídky:
 * - s nabídkou nejdřív nový čas poraženému (tím srážka zmizí), pak kroky vítěze;
 * - bez nabídky nejdřív kroky vítěze, pak ztráta poraženého ({@see CollisionSide::loses()}).
 *
 * Dva kroky jsou řetěz ({@see ChainCommand}), jeden krok je jeho příkaz. Čte ve firmě z kontextu.
 */
final readonly class CollisionResolution
{
    /** Pro model, když nabízený čas kontrolou neprojde; `%s` je důvod odmítnutí. TODO(#746): text bez evalu. */
    public const string OFFER_REFUSED = 'Ten jiný čas druhému zákazníkovi nabídnout nejde: %s Vyber jiný volný čas; volné časy místo jeho termínu ti dá alternative_slots.';

    /** Pro model, když kalendář čas nabídnout neumí (jiný čas by neprošel taky); `%s` je důvod. TODO(#746): text bez evalu. */
    public const string OFFER_WITHOUT_CALENDAR = 'Ten jiný čas druhému zákazníkovi nabídnout nejde: %s Navrhni řešení bez other_time.';

    /** Odmítnutí kalendáře, po kterém nejde nabídnout žádný jiný čas ({@see CalendarFit}, {@see HoldDeadline}). */
    private const array WITHOUT_CALENDAR = ['calendar_sources_missing', 'calendar_not_configured'];

    /** `OfferedTimes` se resolvuje až při použití: táhne scoped svátky a katalog nástrojů je singleton (TurnToolsGraphTest). */
    public function __construct(private CollisionSides $sides, private LostHolds $lostHolds, private Parties $parties) {}

    /**
     * Příkaz karty a věta pro řemeslníka, nebo důvod pro model, proč řešení nejde navrhnout. Nabízený čas ověří
     * za aktéra tahu `$actor` (Hlídač jedná jako Bára).
     *
     * @param  non-empty-list<TimeRange>|null  $offer  jiný čas pro poraženého; `null` = o čas přijde
     * @return array{CommandCall, string}|string
     */
    public function of(Actor $actor, Appointment $winner, Appointment $loser, ?array $offer): array|string
    {
        $winnerSide = $this->sides->find($winner->state->value);
        $loserSide = $this->sides->find($loser->state->value);
        if ($winnerSide === null || $loserSide === null) {
            return 'Aspoň jeden z termínů už nečeká, srážka není. Podívej se, jak termíny stojí teď.';
        }
        if (! in_array($loser->id, $this->lostHolds->pendingAgainst($winner), true) && ! in_array($winner->id, $this->lostHolds->pendingAgainst($loser), true)) {
            return 'Ty dva termíny se nekryjí, srážka mezi nimi není.';
        }
        if ($offer !== null && $this->lostHolds->pendingAgainstAt($loser, $offer) !== []) {
            return 'Čas, který chceš nabídnout, drží jiný čekající termín. Vyber jiný volný čas.';
        }
        $chooser = $this->parties->of($actor);
        try {
            // Tvar času podle druhu, kalendář a lhůta stejně jako u každého času od Báry, ať souhlas neskončí odmítnutím nabídky.
            if ($offer !== null) {
                app(OfferedTimes::class)->check($chooser, $loser->worker_user_id, $loser->kind, $offer, $loser->ownTimeIds());
            }
        } catch (Rejection $rejection) {
            return sprintf(in_array($rejection->reasonCode, self::WITHOUT_CALENDAR, true) ? self::OFFER_WITHOUT_CALENDAR : self::OFFER_REFUSED, $rejection->getMessage());
        }
        $wins = $winnerSide->wins($winner);
        $steps = $offer === null
            ? [...$wins, ...$loserSide->loses($loser, $winner, $wins !== [])]
            : [self::offer($loser, $offer, $chooser->name()), ...$wins];
        if ($steps === []) {
            // Každá strana bez nabídky buď čas vezme krokem, nebo ho krokem ztratí (D7); prázdné řešení je chyba strany.
            throw new LogicException("Řešení srážky {$winner->id} a {$loser->id} nemá žádný krok.");
        }

        // Domluvou vítěze prohrají i další podržení téhož času (třetí zákazník); uvolní je systém, věta je řekne.
        $alsoLost = $wins === [] ? [] : array_values(array_diff($this->lostHolds->ifAgreed($winner), [$loser->id]));

        return [self::command($steps), $this->sentence($winner, $loser, $offer, $alsoLost)];
    }

    /**
     * Krok nabídky jiného času poraženému; `$chosenBy` je aktér, který čas vybral, a akce čas po souhlasu ověří za něj.
     *
     * @param  non-empty-list<TimeRange>  $offer
     */
    private static function offer(Appointment $loser, array $offer, string $chosenBy): CommandCall
    {
        $timezone = Company::current()->timezone;

        return new CommandCall(ProposeAppointmentTimeCommand::NAME, [
            'appointment_id' => $loser->id,
            'version' => $loser->version,
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $offer),
            'chosen_by' => $chosenBy,
        ]);
    }

    /** @param non-empty-list<CommandCall> $steps */
    private static function command(array $steps): CommandCall
    {
        return count($steps) === 1 ? $steps[0] : new CommandCall(ChainCommand::NAME, [
            'steps' => array_map(fn (CommandCall $step) => ['type' => $step->name, 'input' => $step->input], $steps),
        ]);
    }

    /**
     * Co se po souhlasu stane, složené kódem ze stejných vstupů jako kroky (kdo čas dostane, celý nabízený čas
     * i s konci), ne ze slov modelu. Důvod od modelu je na kartě zvlášť (`reason`) a kód ho neověřuje (ADR 0041).
     *
     * Podržení `$alsoLost`, která domluva vítěze uvolní jako prohranou srážku, věta jmenuje zvlášť.
     *
     * @param  non-empty-list<TimeRange>|null  $offer
     * @param  list<string>  $alsoLost
     */
    private function sentence(Appointment $winner, Appointment $loser, ?array $offer, array $alsoLost): string
    {
        $timezone = Company::current()->timezone;
        $kept = 'Čas '.self::spoken($winner->parts(), $timezone).' dostane '.self::customerName($winner).'.';
        $sentence = $offer === null
            ? "{$kept} Druhý zákazník (".self::customerName($loser).') o něj přijde.'
            : "{$kept} Druhému zákazníkovi (".self::customerName($loser).') nabídnu '.self::spoken($offer, $timezone).'.';
        $others = array_map(fn (Appointment $hold) => self::customerName($hold), Appointment::query()->whereIn('id', $alsoLost)->orderBy('created_at')->orderBy('id')->get()->all());

        return $others === [] ? $sentence : $sentence.' O čas přijde i '.implode(', ', $others).'.';
    }

    /**
     * Každá část času i s koncem („ve středu 11. listopadu od 9:00 do 10:00 a …“).
     *
     * @param  list<TimeRange>  $parts
     */
    private static function spoken(array $parts, Timezone $timezone): string
    {
        return implode(' a ', array_map(fn (TimeRange $part) => SpokenTime::between($part, $timezone), $parts));
    }

    private static function customerName(Appointment $appointment): string
    {
        return Person::query()->find(AppointmentCustomer::ofAppointment($appointment->id))?->shownName() ?? 'zákazník bez jména a telefonu';
    }
}
