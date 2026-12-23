<?php

namespace App\Domain\Proposals\Commands\DeleteAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Users\Actions\RequestAccountDeletion;
use App\Domain\Users\Deletion\AccountDeletion;

/**
 * Karta „Smazat účet?“ (#323, story #72): po souhlasu s podpisem zařízení je účet ke smazání ({@see RequestAccountDeletion}).
 * Účet patří uživateli, ne firmě, takže příkaz běží za člena, který souhlasil; karta je v jeho rozhovoru.
 *
 * Vstup je prázdný a text platí v každé firmě uživatele stejně: komu se smaže celá firma a komu jen přístup, se do konce
 * lhůty může změnit (přibude nebo odejde kolega). Den smazání se počítá od souhlasu, karta proto říká počet dní.
 */
final readonly class DeleteAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'delete_account';

    public const string TEXT = 'Smazat účet? Hned tě odhlásím ze všech zařízení a za %d dní se smaže všechno: zakázky, zákazníci, zprávy, nabídky i faktury. '
        .'Do té doby účet obnovíš tím, že se přihlásíš. Firma, ve které je ještě někdo další, zůstane a smaže se jen tvůj přístup.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'smazání účtu';
    }

    public function text(array $input): ?string
    {
        return $input === [] ? sprintf(self::TEXT, AccountDeletion::GRACE_DAYS) : null;
    }

    /** @throws Rejection neplatný vstup, karta mimo rozhovor řemeslníka, účet už ke smazání je */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, [], [], 'invalid_payload');
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Smazání účtu patří do rozhovoru řemeslníka.');
        }
        if (AccountDeletion::of($subject->id) !== null) {
            throw RequestAccountDeletion::pending();
        }
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::user($command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, RequestAccountDeletion::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
