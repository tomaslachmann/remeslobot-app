<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rooms\Outbound\SendTime;

/**
 * Oblast, jejíž zprávy nejdou zákazníkovi (dnes podklady pro účetní): dobou, kdy firma zákazníkům píše, se neřídí a zpráva,
 * kterou pustila dohoda, na ni nečeká ({@see SendTime}, #2549).
 */
interface NotForCustomers extends TemplateArea {}
