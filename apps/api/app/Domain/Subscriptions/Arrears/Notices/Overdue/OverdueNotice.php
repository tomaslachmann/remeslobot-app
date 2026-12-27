<?php

namespace App\Domain\Subscriptions\Arrears\Notices\Overdue;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use App\Support\Time\SpokenTime;
use Closure;

/** Splatnost uplynula a úsporný režim z předplatného teprve přijde. Po lhůtě neplatí: firma mimo úsporný režim má výjimku od provozovatele. */
final readonly class OverdueNotice implements ArrearsNotice
{
    public const string NAME = 'overdue';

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
        $today = $company->today();
        if ($arrears === null || $this->reasons->subscriptionReasonsOf($company) !== [] || ! $arrears->overdue($today) || $arrears->restricted($today)) {
            return null;
        }
        $dueOn = SpokenTime::date($arrears->dueOn);
        $from = SpokenTime::date($arrears->restrictedFrom);

        return fn (TradesmanAddress $address) => "Předplatné pořád není zaplacené, i když mělo být do {$dueOn}. Když platba nepřijde, od {$from} budu zákazníkům jen potvrzovat příjem zpráv a předávat {$address->pick('ti', 'vám')} je. Domluvené termíny platí dál.";
    }
}
