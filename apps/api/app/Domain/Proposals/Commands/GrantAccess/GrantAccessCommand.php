<?php

namespace App\Domain\Proposals\Commands\GrantAccess;

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * „Povolit“ na kartě nabídky přístupu (#1635, `access_offer`): stejná akce jako vypínač v Účtu ({@see GrantAccess}, #77).
 * Ťuknutí je to potvrzení, na kterém udělení zůstává (`AlwaysConfirm`); telefon ho odešle až po tom, co mu oprávnění dal
 * systém. Přístup dostane člen, který ťukl, a jen když karta leží v jeho vlastním rozhovoru (`invalid_subject` jinak):
 * odpověď od cizího člena by dala přístup někomu jinému. Že systém oprávnění dal, server ověřit nemůže.
 */
final readonly class GrantAccessCommand implements DeferredCommand
{
    public const string NAME = 'grant_access';

    public function __construct(private Actions $actions, private AccessKinds $kinds) {}

    /** @return array{access: string} */
    public static function input(string $access): array
    {
        return ['access' => $access];
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** @throws Rejection neplatný vstup, druh, který se z karty nepovoluje, karta mimo rozhovor řemeslníka */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['access'], [], 'invalid_payload');
        if (! $this->kinds->get(PayloadFields::text($input, 'access', 'invalid_payload')) instanceof GrantsOnCard) {
            throw new Rejection('invalid_payload', 'Tenhle přístup se z karty nepovoluje.');
        }
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Nabídka přístupu patří do rozhovoru řemeslníka.');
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
        if ($command->subject->id !== $command->approvedBy) {
            return Result::rejected(new Rejection('invalid_subject', 'Přístup povolí jen člen, kterému byl nabídnut.'));
        }

        return $this->actions->run($actor, new GrantAccess(is_string($command->input['access'] ?? null) ? $command->input['access'] : ''), $command->idempotencyKey);
    }
}
