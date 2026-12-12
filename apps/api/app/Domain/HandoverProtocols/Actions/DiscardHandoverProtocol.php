<?php

namespace App\Domain\HandoverProtocols\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\HandoverProtocols\Events\HandoverProtocolDiscarded;
use App\Domain\HandoverProtocols\HandoverProtocol;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Zahodí nepodepsaný předávací protokol i s odkazy na fotky (story #55: „nepodepsaný jde zahodit“). Zákazník ho
 * nepodepsal, takže smazání nic neruší; soubory fotek zůstanou u zakázky. Podepsaný protokol zahodit nejde.
 */
final readonly class DiscardHandoverProtocol implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(public string $protocolId, public int $expectedVersion) {}

    /**
     * @throws Rejection podepsaný protokol
     * @throws ConflictException protokol má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující protokol (404)
     */
    public function handle(ActionContext $context): array
    {
        $protocol = HandoverProtocol::forChange($this->protocolId, $this->expectedVersion);
        $result = $protocol->recorded($context, HandoverProtocolDiscarded::class);
        DB::table('handover_protocol_photos')->where('protocol_id', $protocol->id)->delete();
        $protocol->delete();

        return $result;
    }
}
