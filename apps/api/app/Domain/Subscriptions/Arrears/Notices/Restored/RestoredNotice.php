<?php

namespace App\Domain\Subscriptions\Arrears\Notices\Restored;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNotice;
use Closure;

/** Platba přišla a úsporný režim skončil; ne, když platí dál z jiného důvodu. */
final readonly class RestoredNotice implements ArrearsNotice
{
    public const string NAME = 'restored';

    public function __construct(private ReducedModeInEffect $reducedMode) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function sentence(Company $company, ?Arrears $arrears): ?Closure
    {
        if ($arrears !== null || $this->reducedMode->for($company->id)) {
            return null;
        }

        return fn (TradesmanAddress $address) => "Platba předplatného přišla, {$address->pick('díky', 'děkuji')}. Zákazníkům zase odpovídám naplno.";
    }
}
