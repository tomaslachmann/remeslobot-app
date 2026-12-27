<?php

namespace App\Domain\Subscriptions\Arrears\Notices\Failed;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use App\Support\Time\SpokenTime;
use Closure;

/** Platba neprošla: do kdy zaplatit a co se jinak kdy stane. Platí do konce splatnosti, dokud firmu v úsporném režimu nedrží důvod z předplatného. */
final readonly class FailedNotice implements ArrearsNotice
{
    public const string NAME = 'failed';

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
        if ($arrears === null || $this->reasons->subscriptionReasonsOf($company) !== [] || $arrears->overdue($company->today())) {
            return null;
        }
        $dueOn = SpokenTime::date($arrears->dueOn);
        $from = SpokenTime::date($arrears->restrictedFrom);

        return fn (TradesmanAddress $address) => "Platba předplatného neprošla. {$address->pick('Zaplať', 'Zaplaťte')} předplatné prosím do {$dueOn}. Když platba nepřijde, od {$from} budu zákazníkům jen potvrzovat příjem zpráv a předávat {$address->pick('ti', 'vám')} je. Domluvené termíny platí dál.";
    }
}
