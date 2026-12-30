<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\CardNote;

use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Jobs\Job;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;

/**
 * Co karta se zněním vlastního textu řekne řemeslníkovi navíc, když záleží na tom, které zakázky se zpráva týká (ADR 0051,
 * #2537). Zakázku, kterou Bára jen navrhla, řekne vždy: jeho „ano“ ji potvrdí (zakladatel 27. 12. 2026: „Potvrdit na
 * kartě (Recommended)“). S ní i dohody, kvůli kterým se ptá, a dohodu jiné zakázky i s jejím názvem, ať ji nečte jako
 * dohodu o zakázce zprávy (zakladatel 27. 12. 2026: „Říct obě zakázky (Recommended)“). Bez zakázky řekne dohody, když
 * zprávu drží i dohoda jen na některé z otevřených zakázek; zákaz té zakázky i s jejím názvem a s tím, že to jisté není. Jiná karta
 * nic navíc neříká.
 *
 * Dohody, které se střetly, tu nejsou: ty karta říká sama a živě (`CardStanding`).
 *
 * @phpstan-import-type Target from CustomerWriting
 */
final readonly class OwnTextCardNote
{
    /** `%s` jsou věty dohod v uvozovkách, spojené „a“; tečka je uvnitř uvozovek (zakladatel 27. 12. 2026: „Bez tečky za uvozovkou (Recommended)“). */
    public const string ASKED = ' Ptám se, protože jsme si řekli: %s';

    /** Zakázka, o které zpráva podle Báry je; `%s` je její název. */
    public const string JOB = ' Zakázka: %s.';

    /** Dohody jiné zakázky téhož zákazníka: `%1$s` je název té zakázky, `%2$s` věty jejích dohod jako u {@see self::ASKED}. */
    public const string ELSEWHERE = ' U zakázky %1$s jsme si řekli: %2$s';

    /** Zakázka zprávy za dohodami jiné zakázky ({@see self::ELSEWHERE}) místo {@see self::JOB}; `%s` je její název. */
    public const string ABOUT = ' Píšu o zakázce %s.';

    /** Za zákazy zakázek, u kterých se neví, jestli se jich zpráva týká (scénář 14; zakladatel 30. 12. 2026): u jedné zakázky, u víc. */
    public const array UNCERTAIN = [' Nevím jistě, jestli se zpráva týká právě jí.', ' Nevím jistě, jestli se zpráva týká některé z nich.'];

    public function __construct(private OwnTextAgreement $agreement) {}

    /**
     * Dovětek věty karty se zprávou `$target` o tématu `$topic`. Karta, která se ptá na puštění zákazu (`$lifting`), svou
     * dohodu cituje sama a řekne se jen zakázka. Čte ve firmě tahu.
     *
     * @param  Target  $target
     */
    public function of(ToolRun $run, array $target, ?string $topic, bool $lifting): string
    {
        $about = $target['job_proposed'] ? $target['job_id'] : null;
        $holding = $lifting ? [] : $this->agreement->holding($run, $target, $topic);
        if ($about === null && ! array_any($holding, fn (Reason $reason): bool => $reason->target->possible)) {
            return '';
        }
        [$here, $elsewhere] = [[], []];
        foreach ($holding as $reason) {
            if ($reason->target->possible && ($about === null ? $reason->says === Execution::Deny : $reason->rule->scopeId !== $about)) {
                $elsewhere[(string) $reason->rule->scopeId][] = $reason;
            } else {
                $here[] = $reason;
            }
        }
        $titles = Job::query()->whereKey(array_filter([$about, ...array_keys($elsewhere)]))->get()->mapWithKeys(fn (Job $job): array => [$job->id => $job->title])->all();
        $note = $here === [] ? '' : sprintf(self::ASKED, self::sentences($here));
        foreach ($elsewhere as $job => $reasons) {
            $note .= sprintf(self::ELSEWHERE, $titles[$job], self::sentences($reasons));
        }

        if ($about === null) {
            return $elsewhere === [] ? $note : $note.self::UNCERTAIN[count($elsewhere) === 1 ? 0 : 1];
        }

        return $note.sprintf($elsewhere === [] ? self::JOB : self::ABOUT, $titles[$about]);
    }

    /** @param  list<Reason>  $reasons */
    private static function sentences(array $reasons): string
    {
        return implode(' a ', array_unique(array_map(fn (Reason $reason): string => "„{$reason->rule->sentence}“", $reasons)));
    }
}
