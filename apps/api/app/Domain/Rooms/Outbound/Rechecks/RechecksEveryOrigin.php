<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Domain\Rooms\Outbound\Actions\ClaimMessage;

/**
 * Přeověření, které platí i pro zprávu, kterou zákazníkovi poslal úkon řemeslníka (původ, který se jinak nepřeověřuje):
 * její obsah řemeslník po souhlasu sám změnil. Ostatní přeověření takovou zprávu nechají být ({@see ClaimMessage}).
 */
interface RechecksEveryOrigin extends Recheck {}
