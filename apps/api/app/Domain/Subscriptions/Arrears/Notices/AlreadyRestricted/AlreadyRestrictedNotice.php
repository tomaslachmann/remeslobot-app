<?php

namespace App\Domain\Subscriptions\Arrears\Notices\AlreadyRestricted;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use Closure;

/**
 * Platba neprošla firmě, kterou v úsporném režimu drží jiný důvod z předplatného, dnes konec zkušebního období (#316).
 * Větu schválil zakladatel 27. 12. 2026 (PR #2489). Platí i po lhůtách, kdy se pro firmu nic nemění, proto ji slyší jednou.
 */
final readonly class AlreadyRestrictedNotice implements ArrearsNotice
{
    public const string NAME = 'already_restricted';

    public function __construct(private ReducedModeReasons $reasons) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function occasion(): NoticeOccasion
    {
        return NoticeOccasion::Unpaid;
    }

    public function sentence(Company $company, ?Arrears $arrears): ?Closure
    {
        if ($arrears === null || array_diff($this->reasons->subscriptionReasonsOf($company), [ArrearsNotices::REASON]) === []) {
            return null;
        }

        return fn (TradesmanAddress $address) => "Platba předplatného neprošla. Zákazníkům dál jen potvrzuji příjem zpráv a předávám {$address->pick('ti', 'vám')} je. Jakmile platba přijde, pojedu zase naplno.";
    }
}
