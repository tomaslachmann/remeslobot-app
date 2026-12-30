<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\CardNote;

use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\LiftableBan;
use App\Domain\Jobs\Job;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\SaidAgreements;

/**
 * Co karta se zněním vlastního textu řekne řemeslníkovi navíc, když záleží na tom, které zakázky se zpráva týká (ADR 0051,
 * #2537): zakázku, kterou Bára jen navrhla a jeho „ano“ ji potvrdí (zakladatel 27. 12. 2026: „Potvrdit na kartě
 * (Recommended)“), a dohody, kvůli kterým se ptá ({@see SaidAgreements}). Jiná karta nic navíc neříká.
 *
 * Dohody, které se střetly, tu nejsou: ty karta říká sama a živě (`CardStanding`).
 *
 * @phpstan-import-type Target from CustomerWriting
 */
final readonly class OwnTextCardNote
{
    /** Zakázka, o které zpráva podle Báry je; `%s` je její název. */
    public const string JOB = ' Zakázka: %s.';

    /** Zakázka zprávy za dohodami jiné zakázky ({@see SaidAgreements::OF_JOB}) místo {@see self::JOB}; `%s` je její název. */
    public const string ABOUT = ' Píšu o zakázce %s.';

    /** Za zákazy zakázek, u kterých se neví, jestli se jich zpráva týká (scénář 14; zakladatel 30. 12. 2026): u jedné zakázky, u víc. */
    public const array UNCERTAIN = [' Nevím jistě, jestli se zpráva týká právě jí.', ' Nevím jistě, jestli se zpráva týká některé z nich.'];

    /**
     * Dovětek věty karty se zprávou `$target`, o které dohody rozhodly `$decision`. Karta, která se ptá na puštění zákazů
     * `$ban`, ty jisté cituje sama. Čte ve firmě tahu.
     *
     * @param  Target  $target
     */
    public static function of(array $target, Decision $decision, ?LiftableBan $ban): string
    {
        $about = self::named($target, $decision);
        $holding = array_values(array_filter($decision->reasons, fn (Reason $reason): bool => ! $reason->conflicts && $reason->decides()?->stricterThan(Execution::Allow) === true));
        if ($about === null && $ban === null && ! array_any($holding, fn (Reason $reason): bool => $reason->target->possible)) {
            return '';
        }
        $rules = $ban?->possible() ?? array_map(fn (Reason $reason): RuleInEffect => $reason->rule, $holding);
        $others = count(SaidAgreements::jobs($rules, $about));

        return SaidAgreements::sentence($rules, $about).match (true) {
            $about !== null => sprintf($others === 0 ? self::JOB : self::ABOUT, Job::query()->findOrFail($about)->title),
            $ban === null || $others === 0 => '',
            default => self::UNCERTAIN[$others === 1 ? 0 : 1],
        };
    }

    /**
     * Zakázka, kterou Bára jen navrhla a karta ji řekne, ať ji „ano“ potvrdí: jen když o zprávě mluví dohoda na zakázce, jinak
     * na ní nezáleží.
     *
     * @param  Target  $target
     */
    public static function named(array $target, Decision $decision): ?string
    {
        return $target['job_proposed'] && $decision->dependsOn(Job::ENTITY) ? $target['job_id'] : null;
    }
}
