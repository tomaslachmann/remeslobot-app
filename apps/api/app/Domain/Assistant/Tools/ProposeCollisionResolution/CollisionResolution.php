<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\LostHolds;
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
use LogicException;

/**
 * Řešení srážky dvou čekajících termínů, jak ho zvolil model (#352, D1 a D7): termín `$winner` dostane sporný
 * čas a druhý (`$loser`) buď dostane nabídku jiného času `$offer`, nebo o čas přijde. Kód hlídá jen, že jde
 * o skutečnou srážku dvou čekajících termínů a že nabízený čas nedrží jiný čekající termín; co je nejlepší,
 * rozhoduje model. Pořadí kroků (D7) je takové, aby selhání pozdějšího kroku nikoho nenechalo bez termínu
 * i bez nabídky:
 * - s nabídkou nejdřív nový čas poraženému (tím srážka zmizí), pak kroky vítěze;
 * - bez nabídky nejdřív kroky vítěze, pak ztráta poraženého ({@see CollisionSide::loses()}).
 *
 * Dva kroky jsou řetěz ({@see ChainCommand}), jeden krok je jeho příkaz. Čte ve firmě z kontextu.
 */
final readonly class CollisionResolution
{
    public function __construct(private CollisionSides $sides, private LostHolds $lostHolds) {}

    /**
     * Příkaz karty a věta pro řemeslníka, nebo důvod pro model, proč řešení nejde navrhnout.
     *
     * @param  non-empty-list<TimeRange>|null  $offer  jiný čas pro poraženého; `null` = o čas přijde
     * @return array{CommandCall, string}|string
     */
    public function of(Appointment $winner, Appointment $loser, ?array $offer): array|string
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
        $wins = $winnerSide->wins($winner);
        $steps = $offer === null
            ? [...$wins, ...$loserSide->loses($loser, $winner, $wins !== [])]
            : [self::offer($loser, $offer), ...$wins];
        if ($steps === []) {
            return 'Takové řešení nic nemění: oba termíny by zůstaly, jak jsou. Rozhodni, kdo čas dostane.';
        }

        return [self::command($steps), $this->sentence($winner, $loser, $offer)];
    }

    /** @param non-empty-list<TimeRange> $offer */
    private static function offer(Appointment $loser, array $offer): CommandCall
    {
        $timezone = Company::current()->timezone;

        return new CommandCall(ProposeAppointmentTimeCommand::NAME, [
            'appointment_id' => $loser->id,
            'version' => $loser->version,
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $offer),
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
     * Co se po souhlasu stane, složené z kroků, ne ze slov modelu: karta nemůže říkat jiné řešení, než jaké se provede.
     *
     * @param  non-empty-list<TimeRange>|null  $offer
     */
    private function sentence(Appointment $winner, Appointment $loser, ?array $offer): string
    {
        $timezone = Company::current()->timezone;
        $contested = $winner->parts()[0] ?? throw new LogicException("Termín {$winner->id} nemá čas.");
        $kept = 'Čas '.SpokenTime::of($contested->start, $timezone).' dostane '.self::customerName($winner).'.';

        return $offer === null
            ? "{$kept} Druhý zákazník (".self::customerName($loser).') o něj přijde.'
            : "{$kept} Druhému zákazníkovi (".self::customerName($loser).') nabídnu '.SpokenTime::of($offer[0]->start, $timezone).'.';
    }

    private static function customerName(Appointment $appointment): string
    {
        $person = Person::query()->find(AppointmentCustomer::ofAppointment($appointment->id));

        return $person->display_name ?? 'Zákazník bez jména';
    }
}
