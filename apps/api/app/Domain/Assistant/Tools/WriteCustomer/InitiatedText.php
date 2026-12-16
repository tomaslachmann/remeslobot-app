<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\InMessagesArea;

/**
 * Typ vlastního textu, který Bára zákazníkovi zahajuje sama ({@see WriteCustomerTool}, #2023), pro povolení z dohod
 * ({@see AreaPermissions}): smí ho, dokud jí to dohoda o samostatnosti v oblasti zpráv dovoluje. Nová firma tu dohodu
 * dostane jako výchozí („jednej sama a dej vědět“) a může ji změnit na „zeptej se“; žádný skrytý výchozí stav v kódu
 * (zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“).
 * Nástroj sám má třídu `Free` (zpráva odejde bez karty); na povolení se ptá nástroj, ne brána.
 */
final readonly class InitiatedText implements ConfirmUntilGranted, InMessagesArea {}
