<?php

namespace App\Domain\AccessGrants\Actions;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;

/**
 * Uživatel přístup udělí (#77): na kartu nabídky nebo vypínačem v Účtu, vždy z telefonu, který oprávnění
 * dává. Parťák přístup udělit nemůže, jen nabídnout; „Teď ne“ udělením končí. Změna přístupů parťáka je vždy
 * na potvrzení (CONTEXT: Třída rizika).
 *
 * Udělení nesmí mít nástroj parťáka ani odpověď větou, jen HTTP z telefonu a „Povolit“ na kartě nabídky (#1635):
 * schválená karta běží jako řemeslník, který ji schválil, takže kontrola „jen člověk sám“ by prošla a přístup by
 * dostal schvalující; proto příkaz karty (`GrantAccessCommand`) pustí jen kartu v rozhovoru téhož člena.
 */
final readonly class GrantAccess implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    public const string PERSON_ONLY = 'access_grant_person_only';

    public function __construct(public string $kind) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $userId = AccessGrants::userOf($context);
        if ($context->actor->kind !== ActorKind::Tradesman) {
            throw new Rejection(self::PERSON_ONLY, 'Přístup se povoluje jen v telefonu uživatele.');
        }
        $kind = app(AccessKinds::class)->get($this->kind);
        $holder = $kind->holder($userId);
        AccessGrants::lock();
        $state = AccessGrants::state($kind->name(), $holder);
        if ($state['state'] === AccessGrants::GRANTED) {
            return $state;
        }

        return AccessGrants::write($context, $kind->name(), $holder, AccessGrants::GRANTED);
    }
}
