<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Person;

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
        $decision = app(RiskPolicy::class)->decideFor($actor, $type, $personId === null ? [] : [new Target(Person::ref($personId), Relation::Subject)]);

        return $actor->under(VerdictCeiling::gate($decision->verdict, $personId, $decision->granted));
    }
}
