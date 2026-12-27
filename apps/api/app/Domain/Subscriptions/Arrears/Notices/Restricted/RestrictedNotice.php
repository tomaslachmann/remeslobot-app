<?php

namespace App\Domain\Subscriptions\Arrears\Notices\Restricted;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use Closure;

/** Úsporný režim kvůli nezaplacenému předplatnému začal; ne, když v něm firmu už dřív držel jiný důvod z předplatného. */
final readonly class RestrictedNotice implements ArrearsNotice
{
    public const string NAME = 'restricted';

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
        if ($arrears === null || $company->mode_reason !== ArrearsNotices::REASON || $this->reasons->subscriptionReasonsOf($company) !== [ArrearsNotices::REASON]) {
            return null;
        }

        return fn (TradesmanAddress $address) => "Předplatné není zaplacené, takže zákazníkům teď jen potvrdím příjem zpráv a předám {$address->pick('ti', 'vám')} je. Domluvené termíny platí dál. Jakmile platba přijde, pojedu zase naplno.";
    }
}
