<?php

namespace App\Domain\Proposals\Commands\DeclineAccess;

use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Kinds\AccessKinds;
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
 * „Teď ne“ na kartě nabídky přístupu (#1634, `access_offer`): stejná akce jako „Teď ne“ z telefonu ({@see DeclineAccess},
 * #77), stav `declined` a 14 dní klid. Běží za člena, který odpověděl: přístup telefonu je jeho a karta je v jeho rozhovoru.
 * Udělený přístup odmítnutí nezmění (`access_already_granted`).
 */
final readonly class DeclineAccessCommand implements DeferredCommand
{
    public const string NAME = 'decline_access';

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

    /** @throws Rejection neplatný vstup, neznámý druh, karta mimo rozhovor řemeslníka */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['access'], [], 'invalid_payload');
        $this->kinds->get(PayloadFields::text($input, 'access', 'invalid_payload'));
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
        return $this->actions->run($actor, new DeclineAccess(is_string($command->input['access'] ?? null) ? $command->input['access'] : ''), $command->idempotencyKey);
    }
}
