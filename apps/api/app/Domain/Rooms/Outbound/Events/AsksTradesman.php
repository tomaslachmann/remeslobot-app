<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\EventType;
use App\Domain\Rooms\Outbound\Questions\AskTradesman;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;

/**
 * Událost odchozí zprávy, která může založit otázku řemeslníkovi: payload nese `ask` (jméno
 * modulu {@see WithdrawalQuestion}) a `attempt`, volitelně `reason` a `local_date`. Zpracuje ji
 * konzument {@see AskTradesman}; podle druhu události se nevětví.
 */
interface AsksTradesman extends EventType {}
