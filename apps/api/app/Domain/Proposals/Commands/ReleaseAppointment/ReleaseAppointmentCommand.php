<?php

namespace App\Domain\Proposals\Commands\ReleaseAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadFields;

/**
 * Řemeslník odpověděl „Uvolnit“ na otázku po lhůtě: termín čekající na zákazníka se uvolní.
 * Běží za řemeslníka, který odpověděl (strana řemeslníka v automatu termínu); termín, který
 * mezitím změnil stav, akce odmítne a návrh skončí `failed`.
 */
final readonly class ReleaseAppointmentCommand implements DeferredCommand
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'release_appointment';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['appointment_id'], [], 'invalid_payload');
        PayloadFields::id($input, 'appointment_id', 'invalid_payload');
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{appointment_id: string} $input */
        $input = $command->input;

        return $this->actions->run($actor, new ReleaseAppointment($input['appointment_id']), $command->idempotencyKey);
    }
}
