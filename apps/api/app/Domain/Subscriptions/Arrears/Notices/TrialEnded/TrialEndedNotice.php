<?php

namespace App\Domain\Subscriptions\Arrears\Notices\TrialEnded;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use Closure;

/**
 * Zkušební období skončilo a firma přešla do úsporného režimu; ne, když ji z něj provozovatel mezitím pustil. Větu
 * schválil zakladatel 27. 12. 2026 (PR #2489).
 */
final readonly class TrialEndedNotice implements ArrearsNotice
{
    public const string NAME = 'trial_ended';

    public function __construct(private ReducedModeReasons $reasons) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function occasion(): NoticeOccasion
    {
        return NoticeOccasion::TrialEnded;
    }

    public function sentence(Company $company, ?Arrears $arrears): ?Closure
    {
        if ($this->reasons->subscriptionReasonsOf($company) === []) {
            return null;
        }

        return fn (TradesmanAddress $address) => "Skončilo zkušební období. Zákazníkům teď jen potvrzuji příjem zpráv a předávám {$address->pick('ti', 'vám')} je. Jakmile předplatné {$address->pick('zaplatíš', 'zaplatíte')}, pojedu zase naplno.";
    }
}
