<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\PersonContact;

/**
 * Místnost člověka, který ještě nenapsal, pro první zprávu na jeho zapsaný kontakt ({@see PersonContact}, #1921).
 * Sama nic neposílá: zprávu do ní zařadí až hranice odchozích zpráv se všemi pravidly. Člověk před místností jako
 * u příjmu i sloučení lidí; sloučený místnost nedostane (`person_merged`, #1113). Má-li člověk místnost, vrátí ji.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka nikdy (`CustomerNever`), a to i parťák myšlení.
 * Zakládá ji odeslání za řemeslníka pod jeho aktérem; pro zprávu, kterou Bára zahajuje sama (Hlídač, #1936), ji
 * zakládá systém přes `ReachableRoom::openForSubject()`, ne tahle třída.
 */
final readonly class OpenPersonRoom implements Action, CustomerNever, Free
{
    public function __construct(public string $personId) {}

    /** @throws Rejection `person_merged` */
    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::share($this->personId);

        return ['room_id' => RoomRecords::forPerson($context, $person->id)->id];
    }
}
