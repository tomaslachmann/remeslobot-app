<?php

namespace App\Domain\CustomerPortal\Messages\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessages;

/**
 * Stopa, že zpráva zákazníkovi s odkazem do portálu neodešla a proč ({@see PortalMessages}, #277): kód z
 * {@see PortalMessageOutcome} v záznamu příkazu pod klíčem zprávy. Věta souhlasu z něj řekne důvod, jaký byl při
 * odeslání, ne jaký je při čtení; opakované provedení stopu přehraje a druhý odkaz nevydá. Nic dalšího nezapisuje.
 */
final readonly class RecordUnsentMessage implements Action, Free
{
    /** @param  string  $documentId  doklad, se kterým zpráva měla odejít (zakázka i člověk jsou z něj) */
    public function __construct(public string $documentId, public string $code) {}

    public function handle(ActionContext $context): array
    {
        return ['code' => $this->code];
    }
}
