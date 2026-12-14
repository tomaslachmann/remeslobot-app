<?php

namespace App\Domain\Proposals\Commands\CancelForTradesman;

use App\Domain\Actions\Action;
use App\Domain\Actions\PayloadFields;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\Appointment\PreviousTime;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Time\Timezone;

/**
 * Zrušení termínu za řemeslníka (#1602): první krok řetězu karty `cancel_appointment`, po něm odejde zpráva zákazníkovi
 * ({@see EndedTimeMessageCommand}). Domluvený termín zruší, nabídku čekající na zákazníka uvolní ({@see CancelForTradesman}).
 * Termín, který mezitím skončil, začal nebo změnil verzi, akce odmítne, řetěz skončí a zpráva neodejde. Kartu smí
 * schválit dohoda o termínech, která zrušení pro zákazníka termínu povolí ({@see GrantedByAgreement}, #1613 část C).
 */
final readonly class CancelForTradesmanCommand extends AppointmentCommand implements ChainableCommand, GrantedByAgreement
{
    public const string NAME = 'cancel_for_tradesman';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup kroku: jediné místo, kde se skládá. Čas rušeného termínu nese krok jen pro kartu ({@see PreviousTime}, #1978).
     *
     * @return array{appointment_id: string, version: int, previous_parts: list<array{starts_at: string, ends_at: string}>}
     */
    public static function input(Appointment $appointment, Timezone $timezone): array
    {
        return [
            'appointment_id' => $appointment->id,
            'version' => $appointment->version,
            PreviousTime::FIELD => PreviousTime::of($appointment, $timezone),
        ];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['appointment_id', 'version'], [PreviousTime::FIELD], 'invalid_payload');
        PayloadFields::id($input, 'appointment_id', 'invalid_payload');
        PayloadFields::count($input, 'version', 'invalid_payload');
        PreviousTime::validate($input);
    }

    public function grantedActions(array $input): array
    {
        /** @var array{appointment_id: string, version: int} $input ověřený vstup */
        return [$this->action($input['appointment_id'], $input['version'], [])];
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new CancelForTradesman($appointmentId, $version);
    }
}
