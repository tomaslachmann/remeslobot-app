<?php

namespace App\Domain\Proposals\Commands\RestoreAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Users\Actions\RestoreAccount;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Karta „Obnovit účet?“ (#323) po přihlášení v ochranné lhůtě: souhlas smazání zruší ({@see RestoreAccount}), bez podpisu.
 * Vstup je konec lhůty ({@see AccountDeletion::stamp()}), ze kterého text říká den smazání.
 */
final readonly class RestoreAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'restore_account';

    public const string TEXT = 'Účet se smaže %s i se vším, co v něm je. Obnovit ho? Všechno zůstane, jak bylo.';

    private const array FIELDS = ['erase_at'];

    public function __construct(private Actions $actions) {}

    /** @return array{erase_at: string} */
    public static function input(AccountDeletion $deletion): array
    {
        return ['erase_at' => $deletion->stamp()];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'obnovení účtu';
    }

    public function text(array $input): ?string
    {
        try {
            PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
            $eraseAt = CarbonImmutable::parse(PayloadFields::text($input, 'erase_at', 'invalid_payload'));
        } catch (Rejection|InvalidFormatException) {
            return null;
        }

        return sprintf(self::TEXT, SpokenTime::date(Company::current()->timezone->localDate($eraseAt)));
    }

    /** @throws Rejection neplatný vstup, karta mimo rozhovor řemeslníka, účet ke smazání není nebo lhůta skončila */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Obnovení účtu patří do rozhovoru řemeslníka.');
        }
        $deletion = AccountDeletion::of($subject->id);
        if ($deletion === null || $deletion->stamp() !== $input['erase_at']) {
            throw new Rejection('account_not_deleted', 'Takovou žádost o smazání účtu řemeslník nemá: účet je už obnovený.');
        }
        if (! $deletion->restorable()) {
            throw RestoreAccount::tooLate();
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::user($command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, new RestoreAccount, $command->idempotencyKey);
    }
}
