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
use App\Domain\Company\Membership;
use App\Domain\People\Names\NameForms;
use LogicException;

/**
 * Jak parťák oslovuje člena v rozhovoru s ním (#1651): „říkej mi Pepo“. Člen ho nastaví jen sám sobě, i přes parťáka,
 * který jedná za něj. Hodnotu říká člen (model ji jen přepíše), kód ji jen uloží a ohlídá tvar ({@see NameForms::storable()}),
 * nic neskloňuje (ADR 0041). Texty zákazníkům se tím nemění (ty čtou tvary jména účtu). Bez očekávané verze jako
 * {@see SetTradesmanAddress}: jediná skalární hodnota „nastav na X“. Událost nezapisuje, hodnota je jen u členství.
 */
final readonly class SetTradesmanSalutation implements Action, ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public function __construct(public string $salutation) {}

    /** @throws Rejection `invalid_salutation`, `member_not_active` */
    public function handle(ActionContext $context): array
    {
        if (! $context->actor->actsForUser() || $context->actor->id === null) {
            throw new LogicException('Oslovení nastavuje člen sám sobě, akce vyžaduje uživatelského aktéra.');
        }
        $salutation = trim($this->salutation);
        if (! NameForms::storable($salutation)) {
            throw new Rejection('invalid_salutation', 'Oslovení musí být neprázdné, krátké a bez řídicích znaků.');
        }
        $own = Membership::activeFor($context->actor->id)
            ?? throw new Rejection('member_not_active', 'Oslovení má jen aktivní člen firmy.');
        $membership = LockedAggregate::find(Membership::class, $own->id);
        if ($membership->salutation === $salutation) {
            return ['version' => $membership->version];
        }
        AggregateVersion::advance($membership, $membership->version);
        $membership->update(['salutation' => $salutation]);

        return ['version' => $membership->version];
    }
}
