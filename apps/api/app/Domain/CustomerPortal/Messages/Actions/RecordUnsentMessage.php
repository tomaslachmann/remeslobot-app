<?php

namespace App\Domain\CustomerPortal\Messages\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;

/**
 * Stopa, že zpráva zákazníkovi s odkazem do portálu neodešla a proč ({@see PortalMessages}, #277): kód z
 * {@see PortalMessageOutcome} v záznamu příkazu pod klíčem zprávy. Věta souhlasu (u zprávy bez karty věta řemeslníkovi) z něj řekne důvod, jaký byl při
 * odeslání, ne jaký je při čtení; opakované provedení stopu přehraje a druhý odkaz nevydá. Nic dalšího nezapisuje.
 */
final readonly class RecordUnsentMessage implements Action, Free
{
    /** @param  string  $recordId  doklad, nabídka nebo předávací protokol, se kterými zpráva měla odejít ({@see PortalMessageRecipient::$recordId}) */
    public function __construct(public string $recordId, public string $code) {}

    public function handle(ActionContext $context): array
    {
        return ['code' => $this->code];
    }
}
