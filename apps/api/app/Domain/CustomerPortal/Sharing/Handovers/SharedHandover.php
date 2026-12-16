<?php

namespace App\Domain\CustomerPortal\Sharing\Handovers;

use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Sharing\SharedRecord;
use App\Domain\HandoverProtocols\HandoverProtocol;

/**
 * Podepsaný předávací protokol: odkaz zakázky protokolu pro jejího zákazníka, stejně jako zpráva s podepsaným
 * protokolem. Nepodepsaný protokol stránka portálu neukazuje.
 */
final readonly class SharedHandover implements SharedRecord
{
    public function recipient(string $id): ?PortalMessageRecipient
    {
        $protocol = HandoverProtocol::query()->whereKey($id)->whereNotNull('signed_at')->first();

        return $protocol !== null ? PortalMessageRecipient::ofJob($protocol->job_id, $protocol->id) : null;
    }
}
