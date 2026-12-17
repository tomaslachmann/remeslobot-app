<?php

namespace App\Domain\AccessGrants\Actions;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Membership;

/**
 * Parťák nabídne přístup uživateli `$userId` (#77; kdy, rozhoduje porada, #1634). Nabídka je jen otázka
 * řemeslníkovi bez dopadu ven, proto volná; udělit přístup nabídka nemůže. Udělený přístup ani přístup
 * po „Teď ne“ nebo po odebrání do konce klidu ({@see AccessGrants::SNOOZE_DAYS} dní) se nenabízí; pak ano
 * (zakladatel 17. 12. 2026 v PR #2097: „Sloučit, ale Bára smí nabídnout znovu“).
 *
 * Značku `CustomerNever` nemá: porada (Hlídač) jedná jako parťák bez uživatele, kterého by značka odmítla
 * stejně jako zákazníka; zákazníka přes odkaz proto odmítá ručně.
 */
final readonly class OfferAccess implements Action, Free
{
    public const string ALREADY_GRANTED = 'access_already_granted';

    public const string SNOOZED = 'access_snoozed';

    public const string NOT_A_MEMBER = 'access_holder_not_member';

    public function __construct(public string $kind, public string $userId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Zákazník přes odkaz se na přístupy řemeslníka neptá.
        if ($context->actor->kind === ActorKind::CustomerLink || Membership::activeFor($this->userId) === null) {
            throw new Rejection(self::NOT_A_MEMBER, 'Přístup jde nabídnout jen uživateli firmy.');
        }
        $kind = app(AccessKinds::class)->get($this->kind);
        $holder = $kind->holder($this->userId);
        AccessGrants::lock();
        $state = AccessGrants::state($kind->name(), $holder);
        if ($state['state'] === AccessGrants::GRANTED) {
            throw new Rejection(self::ALREADY_GRANTED, 'Přístup je už udělený.', $state);
        }
        if (AccessGrants::snoozed($kind->name(), $holder)) {
            throw new Rejection(self::SNOOZED, 'Na tenhle přístup se zatím nemám ptát.', $state);
        }
        if ($state['state'] === AccessGrants::OFFERED) {
            return $state;
        }

        return AccessGrants::write($context, $kind->name(), $holder, AccessGrants::OFFERED);
    }
}
