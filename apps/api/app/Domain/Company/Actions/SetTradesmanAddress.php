<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Events\TradesmanAddressChanged;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\TradesmanAddress;
use LogicException;

/**
 * Oslovení člena firmy (#1646): jestli mu parťák tyká, nebo vyká. Člen ho nastaví jen sám sobě,
 * i přes parťáka, který jedná za něj; oslovení jiného člena se nemění. Vyká jen parťák, texty
 * aplikace tykají dál (rozhodnutí 25. 11. 2026).
 *
 * Příkaz nenese očekávanou verzi, jako přidání role člověku (ADR 0038): je to jediná skalární hodnota „nastav na X“, kdo
 * schválí později, vyhrává bez ztráty dat, a „zastaralé“ by jen obtěžovalo, třeba když mezitím jiná karta (výchozí místo)
 * posunula verzi téhož členství. Verzi členství akce přesto posune.
 */
final readonly class SetTradesmanAddress implements Action, ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public function __construct(public TradesmanAddress $address) {}

    /** @throws Rejection `member_not_active` */
    public function handle(ActionContext $context): array
    {
        // Zákazníka odmítne už třída rizika (`CustomerNever`); systém za člena oslovení neurčuje.
        if (! $context->actor->actsForUser() || $context->actor->id === null) {
            throw new LogicException('Oslovení nastavuje člen sám sobě, akce vyžaduje uživatelského aktéra.');
        }
        $own = Membership::activeFor($context->actor->id)
            ?? throw new Rejection('member_not_active', 'Oslovení má jen aktivní člen firmy.');
        $membership = LockedAggregate::find(Membership::class, $own->id);
        if ($membership->address_form === $this->address) {
            return ['version' => $membership->version];
        }
        AggregateVersion::advance($membership, $membership->version);
        $membership->update(['address_form' => $this->address]);
        $context->record(TradesmanAddressChanged::class, $membership->id, ['version' => $membership->version]);

        return ['version' => $membership->version];
    }
}
