<?php

namespace App\Domain\Proposals\Commands\CancelForTradesman;

use App\Domain\Actions\Action;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;

/**
 * Zrušení termínu za řemeslníka (#1602): první krok řetězu karty `cancel_appointment`, po něm odejde zpráva zákazníkovi
 * ({@see EndedTimeMessageCommand}). Domluvený termín zruší, nabídku čekající na zákazníka uvolní ({@see CancelForTradesman}).
 * Termín, který mezitím skončil, začal nebo změnil verzi, akce odmítne, řetěz skončí a zpráva neodejde.
 */
final readonly class CancelForTradesmanCommand extends AppointmentCommand implements ChainableCommand
{
    public const string NAME = 'cancel_for_tradesman';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup kroku: jediné místo, kde se skládá.
     *
     * @return array{appointment_id: string, version: int}
     */
    public static function input(string $appointmentId, int $version): array
    {
        return ['appointment_id' => $appointmentId, 'version' => $version];
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new CancelForTradesman($appointmentId, $version);
    }
}
