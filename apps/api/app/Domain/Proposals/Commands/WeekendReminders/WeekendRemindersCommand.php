<?php

namespace App\Domain\Proposals\Commands\WeekendReminders;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Rooms\Outbound\Settings\SetWeekendReminders;

/**
 * Odpověď řemeslníka na „Platí zákaz víkendu i pro připomínky termínů?“ (#36, review #186
 * kolo 4): `{allowed}` zapamatuje jako privilegium firmy. Běží za řemeslníka, který odpověděl:
 * okno zpráv mění jen on. Místnost je ta, kde připomínka neodešla.
 */
final readonly class WeekendRemindersCommand implements DeferredCommand
{
    public const string NAME = 'set_weekend_reminders';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['allowed'], [], 'invalid_payload');
        PayloadFields::flag($input, 'allowed', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Otázka na připomínky o víkendu patří do místnosti.');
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
        return $this->actions->run($actor, new SetWeekendReminders($command->input['allowed'] === true), $command->idempotencyKey);
    }
}
