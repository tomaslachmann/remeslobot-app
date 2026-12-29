<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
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
     * Jediný převod zákazníka na cíle dohod pro akce, které své cíle zatím neříkají samy ({@see HasTargets}): akce se
     * týká něčeho u zákazníka, a čeho přesně, se neví. Zmizí, až poslední volající (brána nástrojů před načtením akce a
     * akce s {@see ConcernsCustomer}) cíle deklaruje; pak zůstane jen {@see self::decideFor()}.
     *
     * @return list<Target>
     */
    public static function concerning(?string $personId): array
    {
        return $personId === null ? [] : [new Target(Person::ref($personId), Relation::Subject, Certainty::Within)];
    }

    /**
     * Nejpřísnější rozhodnutí ze tříd, které typ deklaruje, pro akci zákazníka `$personId` ({@see self::concerning()}).
     *
     * @param  class-string  $type
     * @param  string|null  $personId  zákazník, kterého se akce týká (rozsah povolení oblasti)
     *
     * @throws LogicException typ bez třídy rizika (chyba nasazení; architektonický test ji hlídá)
     */
    public function decide(Actor $actor, string $type, ?string $personId = null): RiskDecision
    {
        return $this->decideFor($actor, $type, self::concerning($personId));
    }

    /**
     * Nejpřísnější rozhodnutí ze tříd, které typ deklaruje, pro akci s cíli `$targets`.
     *
     * @param  class-string  $type
     * @param  list<Target>  $targets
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
            // Zákazník jednou: tatáž hodnota pro rozhodnutí i pro rozsah stropu. O dohodách rozhoduje tentýž popis akce
            // jako při schválení karty dohodou: cíle, které akce říká sama, jinak její zákazník.
            $customerId = $action->customerId();
            $decision = $action instanceof HasTargets ? $this->decideAction($actor, $action) : $this->decide($actor, $action::class, $customerId);
            $scope = $ceiling->personId === null ? null : PersonMerge::currentId($ceiling->personId);
            $inScope = $customerId !== null && $scope === strtolower($customerId) ? $ceiling->personId : $customerId;

            return $ceiling->scopeRefusal($decision, $inScope) ?? $ceiling->refusal($decision);
        }

        return $ceiling->refusal($this->decideAction($actor, $action));
    }

    /**
     * Rozhodnutí pro skutečnou akci: povolení oblasti pro cíle, které sama říká ({@see HasTargets}), jinak v rozsahu
     * jejího zákazníka ({@see ConcernsCustomer}), akce
     * výslovně bez zákazníka ({@see ConcernsNoCustomer}) jen s povoleními pro všechny. Akce, která neřekne ani jedno,
     * povolení oblasti nedostane (fail-closed, review #348 S3). Čte ho strop verdiktu i schválení karty dohodou.
     */
    public function decideAction(Actor $actor, Action $action): RiskDecision
    {
        $reach = self::reach($action);

        return $reach === null ? $this->fold($actor, $action::class, fn (): bool => false) : $this->decideFor($actor, $action::class, ...$reach);
    }

    /**
     * Cíle a účinek skutečné akce, jak o nich rozhodují dohody ({@see self::decideAction()}); `null` u akce, která
     * neřekne ani cíle, ani zákazníka, ani že žádného nemá.
     *
     * @return array{list<Target>, Effect}|null
     */
    public static function reach(Action $action): ?array
    {
        return match (true) {
            $action instanceof HasTargets => [$action->targets(), $action->effect()],
            $action instanceof ConcernsCustomer => [self::concerning($action->customerId()), Effect::Internal],
            $action instanceof ConcernsNoCustomer => [[], Effect::Internal],
            default => null,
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
