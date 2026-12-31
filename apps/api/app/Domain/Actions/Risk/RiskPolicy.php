<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\PersonCustomer;
use Closure;
use LogicException;

/**
 * Rozhodnutí podle třídy rizika za běhu: co se stane s akcí daného typu, když ji chce aktér
 * provést. Třídu bere jen ze statické deklarace typu ({@see RiskClasses}), povolení oblasti
 * z {@see AreaPermissions}. Čte ji brána nástrojů parťáka i `Actions::run` (odmítnutí a strop
 * verdiktu).
 */
final readonly class RiskPolicy
{
    public function __construct(
        private RiskClasses $classes,
        private AreaPermissions $permissions,
    ) {}

    /**
     * Nejpřísnější rozhodnutí ze tříd, které typ deklaruje, pro akci s cíli `$targets`.
     *
     * @param  class-string  $type
     * @param  list<Target>  $targets
     *
     * @throws LogicException typ bez třídy rizika (chyba nasazení; architektonický test ji hlídá)
     */
    public function decideFor(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): RiskDecision
    {
        $known = null;

        return $this->fold($actor, $type, function () use ($actor, $type, $targets, $effect, &$known): bool {
            return $known ??= $this->permissions->granted($actor, $type, $targets, $effect);
        });
    }

    /**
     * Odmítnutí typu pro aktéra (`Actions::run`), bez dotazu na povolení oblasti: odmítají jen
     * třídy, které se na povolení neptají (zákazník nikdy), takže na něm odmítnutí nezávisí.
     * Schválená tabulka v testech to hlídá (verdikt „odmítni“ je stejný s povolením i bez).
     *
     * @param  class-string  $type
     */
    public function refusal(Actor $actor, string $type): ?Rejection
    {
        return $this->fold($actor, $type, fn (): bool => false)->refusal();
    }

    /**
     * Odmítnutí akce, kterou nepustí strop verdiktu aktéra ({@see VerdictCeiling}), nebo `null`
     * (aktér bez stropu). Rozhodne třídu rizika pro skutečnou akci ({@see self::decideAction()}), ne pro typ a zákazníka,
     * kterého brána dostala od nástroje, a ověří, že zákazník akce ({@see ConcernsCustomer}) je v rozsahu stropu (i
     * akce bez zákazníka je mimo rozsah zákazníka, {@see VerdictCeiling::scopeRefusal()}). Akce, která dohodám neřekne, čeho se týká ({@see HasTargets}), povolení oblasti nedostane
     * (fail-closed, review #348 S3): pod stropem z brány projde jen jako volná.
     *
     * Rozsah stropu sloučeného člověka (brána rozhodla před sloučením) vede na výsledného, stejně jako zákazník akce
     * ({@see PersonCustomer}): akci se starým ID pak odmítne až stráž kódem `person_merged` s výsledným, ne
     * `outside_ceiling_scope` (#1113). Jádro stropu zákazníka dál porovnává přesně.
     *
     * Strop s rozsahem zakázky (odkaz do portálu, {@see VerdictCeiling::onJob()}) odmítne nejdřív akci jiné zakázky
     * a akci, která zakázku nedeklaruje ({@see ConcernsJob}); rozsah zákazníka a třída rizika platí dál.
     */
    public function ceilingRefusal(Actor $actor, Action $action): ?Rejection
    {
        $ceiling = $actor->ceiling;
        if ($ceiling === null) {
            return null;
        }
        $outsideJob = $ceiling->jobRefusal(fn (): ?string => $action instanceof ConcernsJob ? $action->jobId() : null);
        if ($outsideJob !== null) {
            return $outsideJob;
        }
        $decision = $this->decideAction($actor, $action);
        if ($action instanceof ConcernsCustomer) {
            $customerId = $action->customerId();
            $scope = $ceiling->personId === null ? null : PersonMerge::currentId($ceiling->personId);
            $inScope = $customerId !== null && $scope === strtolower($customerId) ? $ceiling->personId : $customerId;

            return $ceiling->scopeRefusal($decision, $inScope) ?? $ceiling->refusal($decision);
        }

        return $ceiling->refusal($decision);
    }

    /**
     * Rozhodnutí pro skutečnou akci: povolení oblasti pro cíle, které sama říká ({@see HasTargets}). Akce, která je neřekne,
     * povolení oblasti nedostane (fail-closed, review #348 S3). Čte ho strop verdiktu i schválení karty dohodou.
     */
    public function decideAction(Actor $actor, Action $action): RiskDecision
    {
        return $action instanceof HasTargets
            ? $this->decideFor($actor, $action::class, $action->targets(), $action->effect())
            : $this->fold($actor, $action::class, fn (): bool => false);
    }

    /**
     * @param  class-string  $type
     * @param  Closure(): bool  $granted
     */
    private function fold(Actor $actor, string $type, Closure $granted): RiskDecision
    {
        $strictest = null;

        foreach ($this->classes->of($type) as $class) {
            $decision = $class->decide($actor, $granted);
            $strictest = $strictest === null || $decision->stricterThan($strictest) ? $decision : $strictest;
        }

        return $strictest ?? throw new LogicException("Typ {$type} nedeklaruje třídu rizika.");
    }
}
