<?php

namespace App\Domain\Proposals\Commands\ReleaseLostCollision;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\ReleaseLostHold;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\ChainableCommand;

/**
 * Řemeslník přijal návrh řešení srážky s jeho nabídkou: pozdější podržení prohrálo srážku
 * s termínem `winner_appointment_id` a uvolní se jako po domluvě vítěze (`lost_collision`,
 * stejná akce {@see ReleaseLostHold}).
 */
final readonly class ReleaseLostCollisionCommand extends AppointmentCommand implements ChainableCommand
{
    private const string WINNER = 'winner_appointment_id';

    public function name(): string
    {
        return 'release_lost_collision';
    }

    protected function relatedIds(): array
    {
        return [self::WINNER];
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new ReleaseLostHold($appointmentId, $related[self::WINNER], $version);
    }
}
