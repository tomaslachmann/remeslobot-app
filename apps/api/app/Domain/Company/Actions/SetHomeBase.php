<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Events\HomeBaseChanged;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\MemberHomeBases;
use App\Domain\Company\Membership;
use LogicException;

/**
 * Výchozí místo člena firmy (#819): člen ho nastaví jen sám sobě, i přes parťáka, který jedná
 * za něj. Místo celé nahradí. Geocoding akce nevolá, běží v transakci: adresu ověří volající
 * předem ({@see MemberHomeBases::confirm()}), ukázková data dávají vlastní souřadnice.
 *
 * TODO(#296): vstup příkazu nese adresu člena; výmaz ji musí smazat i tady (ADR 0040).
 */
final readonly class SetHomeBase implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
{
    public function __construct(public HomeBase $homeBase, public int $expectedVersion) {}

    /** @throws Rejection `invalid_home_base`, `member_not_active` */
    public function handle(ActionContext $context): array
    {
        // Zákazníka odmítne už třída rizika (`CustomerNever`); systém za člena místo neurčuje.
        if (! $context->actor->actsForUser() || $context->actor->id === null) {
            throw new LogicException('Výchozí místo nastavuje člen sám sobě, akce vyžaduje uživatelského aktéra.');
        }
        $homeBase = $this->homeBase->validated();
        $own = Membership::activeFor($context->actor->id)
            ?? throw new Rejection('member_not_active', 'Výchozí místo má jen aktivní člen firmy.');
        $membership = LockedAggregate::find(Membership::class, $own->id);
        AggregateVersion::expect($membership, $this->expectedVersion);
        // `located`: má místo polohu, ze které půjdou počítat dojezdy?
        $located = $homeBase->placeId !== null || $homeBase->point !== null;
        if ($membership->homeBase()?->equals($homeBase) === true) {
            return ['version' => $membership->version, 'located' => $located];
        }
        AggregateVersion::advance($membership, $this->expectedVersion);
        $membership->update([
            'home_base_address' => $homeBase->address,
            'home_base_place_id' => $homeBase->placeId,
            'home_base_latitude' => $homeBase->point?->latitude,
            'home_base_longitude' => $homeBase->point?->longitude,
        ]);
        $context->record(HomeBaseChanged::class, $membership->id, ['version' => $membership->version]);

        return ['version' => $membership->version, 'located' => $located];
    }
}
