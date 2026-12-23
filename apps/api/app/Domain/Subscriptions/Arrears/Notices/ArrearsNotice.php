<?php

namespace App\Domain\Subscriptions\Arrears\Notices;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Support\Registry\Named;
use Closure;

/**
 * Věta Báry o nezaplaceném předplatném (#320), modul v registru {@see ArrearsNoticeKinds}. Nejvýš jedna věta
 * platí naráz; nová věta = nový modul a registrace.
 */
interface ArrearsNotice extends Named
{
    /**
     * Věta pro oslovení člena, nebo `null`, když pro firmu dnes neplatí. Volá se v kontextu firmy.
     *
     * @param  Arrears|null  $arrears  běžící lhůty; `null`, když platba nezaplacení právě ukončila
     * @return (Closure(TradesmanAddress): string)|null
     */
    public function sentence(Company $company, ?Arrears $arrears): ?Closure;
}
