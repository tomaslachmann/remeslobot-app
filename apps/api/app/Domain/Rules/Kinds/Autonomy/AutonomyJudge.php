<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Jobs\JobCustomer;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\PossibleJobs;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\Job\JobScopeType;

/**
 * Co o úkonu říká dohoda o samostatnosti ({@see AutonomyKind}, #1446): smí ho Bára provést sama, nebo se má zeptat.
 * Mluví jen o úkonu s oblastí; která dohoda rozhoduje, říká {@see AutonomyRules::governing()}. Úkon s podpisem
 * povolí jen dohoda, kterou řemeslník podepsal (#1617); nepodepsaná o něm neříká nic.
 *
 * - Rozhoduje se pro každého z lidí úkonu (příjemce, zákazník, za koho příjemce píše) a platí přísnější; komu dohoda
 *   chybí, u toho se Bára zeptá. Když chybí všem, druh neříká nic.
 * - Úkon o zakázce řídí i dohoda na jejím rozsahu (ADR 0051, scénář 15), dokud zakázka patří zákazníkovi úkonu
 *   ({@see JobCustomer::is()}).
 * - Úkon, u kterého se neví, které zakázky se týká ({@see Act::$scopeCertain}), podrží „zeptej se“ na kterékoli
 *   otevřené zakázce zákazníka ({@see PossibleJobs}); povolení na zakázce se nepoužije (invariant 2).
 * - Důvody jmenují každou dohodu, která o úkonu mluví, i tu, kterou přebila konkrétnější (scénář 12).
 *
 * Úroveň „sama“ navíc ztiší oznámení o zprávě zákazníkovi, kterou Bára zahájila sama (vlastní text #2023, šablona
 * #56). Úkon z brány oznamuje vždy.
 */
final readonly class AutonomyJudge implements Judge
{
    public function __construct(private AutonomyRules $rules, private PossibleJobs $jobs) {}

    public function judge(Act $act): ?Judgement
    {
        if ($act->area === null) {
            return null;
        }
        $people = [...$act->others, $act->customerId];
        $governing = [];
        $reasons = [];
        foreach ($people as $index => $personId) {
            $job = $index === array_key_last($people) && $act->jobId !== null && JobCustomer::is($act->jobId, $personId) ? $act->jobId : null;
            $governing[] = $this->governing($act, $personId, $job, $reasons);
        }
        $missing = in_array(null, $governing, true);
        $governing = array_values(array_filter($governing));
        if ($governing === []) {
            return null;
        }
        foreach ($this->jobs->of($act, AutonomyKind::NAME) as $job) {
            $rule = $this->governing($act, $act->customerId, $job);
            if ($rule?->scopeType === JobScopeType::NAME && ! self::allows($rule)) {
                $reasons[(string) $rule->versionId] = new Reason(Execution::RequireApproval, $rule, $act->customerId, scopeUncertain: true);
                $governing[] = $rule;
            }
        }
        $asks = array_find($governing, fn (RuleInEffect $rule): bool => ! self::allows($rule));
        $decides = $reasons[(string) ($asks ?? $governing[0])->versionId];
        unset($reasons[(string) $decides->rule->versionId]);
        if ($asks === null && $missing) {
            // Povolení nepokrývá všechny lidi úkonu: o provedení nerozhodne a Bára se zeptá jako bez dohody.
            return new Judgement(new Reason(null, $decides->rule, $decides->personId), others: array_values($reasons));
        }
        $alone = array_all($governing, fn (RuleInEffect $rule): bool => AutonomyKind::levelOf($rule->params) === AutonomyKind::ALONE);

        return new Judgement($decides, $alone && $act->initiatesMessage() ? Inform::Log : null, array_values($reasons));
    }

    /**
     * Dohoda, která o úkonu rozhoduje pro člověka `$personId` (u zakázky `$jobId`), nebo `null`, když žádná nerozhoduje
     * nebo úkon s podpisem nepodepsal. Do `$reasons` přidá dohody, které o úkonu pro něj mluví (podle verze, jednou).
     *
     * @param  array<string, Reason>  $reasons
     */
    private function governing(Act $act, ?string $personId, ?string $jobId, array &$reasons = []): ?RuleInEffect
    {
        $layers = $this->rules->layersFor($personId, $jobId);
        $rule = $layers === null ? null : $this->rules->governing($layers, (string) $act->area, $act->topic);
        if ($layers === null || $rule === null || ($act->needsSignedAgreement && ! $rule->signed)) {
            return null;
        }
        foreach ($this->rules->met($layers, (string) $act->area, $act->topic) as $met) {
            $known = $reasons[(string) $met['rule']->versionId] ?? null;
            if ($known === null || ($known->overruled && $met['decides'])) {
                $reasons[(string) $met['rule']->versionId] = new Reason(self::allows($met['rule']) ? Execution::Allow : Execution::RequireApproval, $met['rule'], $personId, overruled: ! $met['decides']);
            }
        }

        return $rule;
    }

    private static function allows(RuleInEffect $rule): bool
    {
        return AutonomyKind::grants(AutonomyKind::levelOf($rule->params));
    }
}
