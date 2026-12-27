<?php

namespace App\Domain\Subscriptions\Arrears\Notices;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Support\Registry\Named;
use Closure;

/**
 * Věta Báry o nezaplaceném předplatném (#320) nebo o konci zkušebního období (#316), modul v registru
 * {@see ArrearsNoticeKinds}. U jedné příležitosti platí nejvýš jedna věta; nová věta = nový modul a registrace.
 */
interface ArrearsNotice extends Named
{
    public function occasion(): NoticeOccasion;

    /**
     * Věta pro oslovení člena, nebo `null`, když pro firmu dnes neplatí. Volá se v kontextu firmy.
     *
     * @param  Arrears|null  $arrears  běžící lhůty, jen u {@see NoticeOccasion::Unpaid}
     * @return (Closure(TradesmanAddress): string)|null
     */
    public function sentence(Company $company, ?Arrears $arrears): ?Closure;
}
