<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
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
     * Nejpřísnější rozhodnutí ze tříd, které typ deklaruje.
     *
     * @param  class-string  $type
     * @param  string|null  $personId  zákazník, kterého se akce týká (rozsah povolení oblasti)
     *
     * @throws LogicException typ bez třídy rizika (chyba nasazení; architektonický test ji hlídá)
     */
    public function decide(Actor $actor, string $type, ?string $personId = null): RiskDecision
    {
        $known = null;

        return $this->fold($actor, $type, function () use ($actor, $type, $personId, &$known): bool {
            return $known ??= $this->permissions->granted($actor, $type, $personId);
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
     * (aktér bez stropu). Rozhodne třídu rizika pro skutečný typ akce v rozsahu jejího zákazníka
     * ({@see ConcernsCustomer}; i akce bez zákazníka je mimo rozsah zákazníka,
     * {@see VerdictCeiling::scopeRefusal()}), ne pro typ a zákazníka, kterého brána dostala od
     * nástroje. Akce, která zákazníka nedeklaruje ani nenese {@see ConcernsNoCustomer}, povolení
     * oblasti nedostane (fail-closed, review #348 S3): pod stropem z brány projde jen jako volná.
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
        if ($action instanceof ConcernsCustomer) {
            // Zákazník jednou: tatáž hodnota pro rozhodnutí i pro rozsah stropu.
            $customerId = $action->customerId();
            $decision = $this->decide($actor, $action::class, $customerId);
            $scope = $ceiling->personId === null ? null : PersonMerge::currentId($ceiling->personId);
            $inScope = $customerId !== null && $scope === strtolower($customerId) ? $ceiling->personId : $customerId;

            return $ceiling->scopeRefusal($decision, $inScope) ?? $ceiling->refusal($decision);
        }

        return $ceiling->refusal($this->decideAction($actor, $action));
    }

    /**
     * Rozhodnutí pro skutečnou akci: povolení oblasti v rozsahu jejího zákazníka ({@see ConcernsCustomer}), akce
     * výslovně bez zákazníka ({@see ConcernsNoCustomer}) jen s povoleními pro všechny. Akce, která neřekne ani jedno,
     * povolení oblasti nedostane (fail-closed, review #348 S3). Čte ho strop verdiktu i schválení karty dohodou.
     */
    public function decideAction(Actor $actor, Action $action): RiskDecision
    {
        return match (true) {
            $action instanceof ConcernsCustomer => $this->decide($actor, $action::class, $action->customerId()),
            $action instanceof ConcernsNoCustomer => $this->decide($actor, $action::class),
            default => $this->fold($actor, $action::class, fn (): bool => false),
        };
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
