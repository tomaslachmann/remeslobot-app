<?php

namespace App\Domain\Subscriptions\Arrears\Notices\Capped;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use Closure;

/**
 * Platba přišla, ale úsporný režim dál drží strop útraty (zakladatel 23. 12. 2026: „Ano, krátce a pravdivě“). Jestli
 * ho drží, ví jen stav stropu ({@see SpendingCap}): důvod z útraty, nebo útrata nad tvrdým stropem.
 */
final readonly class CappedNotice implements ArrearsNotice
{
    public const string NAME = 'capped';

    public function __construct(private SpendingCap $cap) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function occasion(): NoticeOccasion
    {
        return NoticeOccasion::Paid;
    }

    public function sentence(Company $company, ?Arrears $arrears): ?Closure
    {
        if ($this->cap->state($company->id) !== SpendingCapState::Hard) {
            return null;
        }

        return fn (TradesmanAddress $address) => "Platba předplatného přišla, {$address->pick('díky', 'děkuji')}. Můj měsíční objem je ale vyčerpaný, takže do konce měsíce zákazníkům dál jen potvrdím příjem zpráv a předám {$address->pick('ti', 'vám')} je; začátkem dalšího měsíce zase pojedu naplno.";
    }
}
