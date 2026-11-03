<?php

namespace App\Domain\Proposals\Commands\Appointment;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadFields;

/**
 * Společný základ odložených příkazů z odpovědi řemeslníka na otázku k termínu (#27): vstup je
 * jen `appointment_id`, běží za řemeslníka, který odpověděl (strana řemeslníka v automatu
 * termínu), bez podpisu. Termín, který mezitím změnil stav, akce odmítne a návrh skončí `failed`.
 * Modul určí jméno a akci termínu.
 */
abstract readonly class AppointmentCommand implements DeferredCommand
{
    public function __construct(private Actions $actions) {}

    /** Akce termínu, kterou odpověď provede. */
    abstract protected function action(string $appointmentId): Action;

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

        return $this->actions->run($actor, $this->action($input['appointment_id']), $command->idempotencyKey);
    }
}
