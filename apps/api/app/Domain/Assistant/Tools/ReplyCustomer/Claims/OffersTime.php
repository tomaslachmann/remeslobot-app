<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Calendar\AppointmentKind;
use App\Support\Time\TimeRange;

/**
 * Druh tvrzení, kterým Bára zákazníkovi nabízí čas (#714). Co takový druh vydá, si firma zapamatuje,
 * až odpověď doopravdy odejde. Podržení se podle záznamu neřídí (jedna lhůta, `HoldDeadline`). Nástroj ani odchozí
 * zprávy se neptají, o který druh jde, jen jestli tohle umí.
 */
interface OffersTime
{
    /**
     * Časy, které tvrzení zákazníkovi nabízí. Volá se jen s tvrzením, kterému {@see ClaimKind::support()}
     * dalo oporu, v kontextu firmy tahu.
     *
     * @param  array<string, mixed>  $claim  tvrzení, jak ho poslal model
     * @return list<array{worker_user_id: string, kind: AppointmentKind, during: TimeRange}>
     */
    public function offeredTimes(array $claim, ScriptContent $script): array;
}
