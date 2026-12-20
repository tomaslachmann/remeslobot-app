<?php

namespace App\Domain\Proposals\Commands\RevokeAccess;

use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\AccessGrants\Kinds\AccessKinds;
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
use Illuminate\Support\Facades\Lang;

/**
 * Karta „Vypnout přístup ke kalendáři?“ (#1634, story #82 UC-4, „kalendář ti už nedám“): stejná akce jako vypínač v Účtu
 * ({@see RevokeAccess}, #77), stav `revoked` a smazání dat druhu (u kontaktů otisky). Změna přístupů je vždy na potvrzení
 * (`AlwaysConfirm`), proto karta, bez podpisu: přístup jen ubírá a jde znovu udělit. Běží za člena, který souhlasil:
 * přístup telefonu je jeho a karta je v jeho rozhovoru; přesměrování hovorů je přístup firmy.
 */
final readonly class RevokeAccessCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'revoke_access';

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

    public function kindLabel(): string
    {
        return 'vypnutí přístupu';
    }

    public function text(array $input): ?string
    {
        $access = $input['access'] ?? null;
        $key = 'access_grants.kinds.'.(is_string($access) ? $access : '').'.to';
        if (! is_string($access) || $this->kinds->find($access) === null || ! Lang::has($key)) {
            return null;
        }

        return sprintf('Vypnout přístup %s? Smaže se i to, co se z něj už načetlo.', __($key));
    }

    /** @throws Rejection neplatný vstup, neznámý druh, karta mimo rozhovor řemeslníka */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['access'], [], 'invalid_payload');
        $this->kinds->get(PayloadFields::text($input, 'access', 'invalid_payload'));
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Vypnutí přístupu patří do rozhovoru řemeslníka.');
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
        return $this->actions->run($actor, new RevokeAccess(is_string($command->input['access'] ?? null) ? $command->input['access'] : ''), $command->idempotencyKey);
    }
}
