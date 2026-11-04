<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\RiskPolicy;

/**
 * Aktér pod stropem verdiktu, který by nastavila brána (#344) pro nástroj typu `$type` v rozsahu
 * zákazníka `$personId`: testy na úrovni akce bez tahu a nástroje (nástroje přinese #345).
 */
final class GateCeiling
{
    /**
     * @param  class-string  $type
     */
    public static function under(Actor $actor, string $type, ?string $personId): Actor
    {
        $decision = app(RiskPolicy::class)->decide($actor, $type, $personId);

        return $actor->under(VerdictCeiling::gate($decision->verdict, $personId, $decision->granted));
    }
}
