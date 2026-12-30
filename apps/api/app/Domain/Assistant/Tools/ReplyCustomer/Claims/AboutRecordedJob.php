<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

/**
 * Tvrzení o záznamu, který svou zakázku zná: rozhodují o něm dohody té zakázky, ne odhad podle zákazníka. Model pošle jen ID
 * záznamu a celou větu o něm skládá kód.
 */
interface AboutRecordedJob extends RecordOnJob
{
    /**
     * Zakázka záznamu, nebo `null`, když je bez zakázky. Čte ve firmě volajícího.
     *
     * @param  array<string, mixed>  $claim  tvrzení s oporou
     */
    public function jobId(array $claim): ?string;
}
