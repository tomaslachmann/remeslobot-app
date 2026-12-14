<?php

namespace App\Domain\Proposals\Commands\Appointment;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Společný základ odložených příkazů z odpovědi řemeslníka na otázku k termínu (#27): vstup je
 * `appointment_id` a verze termínu, na kterou se otázka ptala (stará odpověď po novém čase skončí
 * konfliktem verze, review #185, N1), a ID dalších termínů, které modul potřebuje
 * ({@see self::relatedIds()}). Běží za řemeslníka, který odpověděl (strana řemeslníka v automatu
 * termínu), bez podpisu. Termín, který mezitím změnil stav, akce odmítne a návrh skončí `failed`.
 * Modul určí jméno a akci termínu.
 */
abstract readonly class AppointmentCommand implements DeferredCommand
{
    public function __construct(private Actions $actions) {}

    /**
     * Akce termínu, kterou odpověď provede.
     *
     * @param  array<string, string>  $related  ID dalších termínů podle {@see self::relatedIds()}
     */
    abstract protected function action(string $appointmentId, int $version, array $related): Action;

    /**
     * Pole vstupu s ID dalších termínů, které akce potřebuje (u prohrané srážky vítěz); výchozí žádná.
     *
     * @return list<string>
     */
    protected function relatedIds(): array
    {
        return [];
    }

    /**
     * Nepovinná pole vstupu navíc; výchozí žádná.
     *
     * @return list<string>
     */
    protected function optionalFields(): array
    {
        return [];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['appointment_id', 'version', ...$this->relatedIds()], $this->optionalFields(), 'invalid_payload');
        PayloadFields::id($input, 'appointment_id', 'invalid_payload');
        PayloadFields::count($input, 'version', 'invalid_payload');
        foreach ($this->relatedIds() as $field) {
            PayloadFields::id($input, $field, 'invalid_payload');
        }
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
        /** @var array{appointment_id: string, version: int} $input */
        $input = $command->input;
        /** @var array<string, string> $related */
        $related = array_intersect_key($command->input, array_flip($this->relatedIds()));

        return $this->actions->run($actor, $this->action($input['appointment_id'], $input['version'], $related), $command->idempotencyKey);
    }
}
