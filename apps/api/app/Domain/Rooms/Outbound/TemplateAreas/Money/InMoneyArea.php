<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Money;

use App\Domain\Actions\Risk\ActsInternally;

/**
 * Značka typu akce v oblasti peněz ({@see MoneyArea}): povolení oblasti platí pro typ jen s ní (#1613). Nese ji jen
 * vystavení faktury (#1617). Další typ sem patří až s rozhodnutím zakladatele; věta {@see MoneyArea::autonomyAbout()}
 * pak musí říct i jeho.
 */
interface InMoneyArea extends ActsInternally {}
