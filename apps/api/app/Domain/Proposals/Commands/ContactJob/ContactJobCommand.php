<?php

namespace App\Domain\Proposals\Commands\ContactJob;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Actions\MoveAwaitingMessages;
use App\Domain\Rooms\Actions\ReleaseAwaitingMessages;

/**
 * Odpověď na otázku, které zakázky se zpráva kontaktní osoby týká (#137), `{job_id}`: zakázka zprávy přesune do místnosti
 * jejího zákazníka ({@see MoveAwaitingMessages}), `null` je nechá v místnosti osoby a pustí k vyřízení
 * ({@see ReleaseAwaitingMessages}). Místnost je subjekt karty, nikdy vstup. Běží za řemeslníka, který odpověděl.
 */
final readonly class ContactJobCommand implements DeferredCommand
{
    public const string NAME = 'place_contact_messages';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @throws Rejection neplatný vstup, karta mimo místnost */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['job_id'], [], 'invalid_payload');
        PayloadFields::id($input, 'job_id', 'invalid_payload', nullable: true);
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Otázka na zakázku patří do místnosti kontaktní osoby.');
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
        /** @var array{job_id: string|null} $input */
        $input = $command->input;
        $roomId = $command->subject->id;
        $action = $input['job_id'] === null ? new ReleaseAwaitingMessages($roomId) : new MoveAwaitingMessages($roomId, $input['job_id']);

        return $this->actions->run($actor, $action, $command->idempotencyKey);
    }
}
