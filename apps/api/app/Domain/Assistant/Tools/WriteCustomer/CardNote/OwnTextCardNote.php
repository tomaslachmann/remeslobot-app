<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\CardNote;

use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Jobs\Job;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use App\Support\Tenancy\CompanyContext;

/**
 * Co karta se zněním vlastního textu řekne řemeslníkovi navíc (ADR 0051, #2537): kvůli kterým dohodám se Bára ptá
 * (scénář 12; zakladatel 27. 12. 2026: „Schvaluji (Recommended)“), a u zprávy, jejíž zakázku navrhla Bára a u jiné
 * zakázky zákazníka platí přísnější dohoda, i kterou zakázku myslí (zakladatel 27. 12. 2026: „Potvrdit na kartě
 * (Recommended)“). Karta, na kterou zpráva jde z jiného důvodu (řemeslník ji chtěl vidět, okno zpráv), nic navíc neříká.
 */
final readonly class OwnTextCardNote
{
    /** Za větou karty; `%s` jsou věty dohod v uvozovkách, spojené „a“. */
    public const string ASKED = ' Ptám se, protože jsme si řekli: %s.';

    /** Zakázka, o které zpráva podle Báry je; `%s` je její název. */
    public const string JOB = ' Zakázka: %s.';

    public function __construct(private OwnTextAgreement $agreement) {}

    /**
     * Dovětek věty karty pro zprávu cíli `$target` s tématem `$topic`; prázdný, když se Bára kvůli dohodě neptá.
     * `$jobProposed` říká, že zakázku zprávy navrhla Bára (tah řemeslníka) a řemeslník ji kartou potvrzuje.
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string}  $target
     */
    public function of(ToolRun $run, array $target, ?string $topic, bool $jobProposed): string
    {
        $unsure = $jobProposed ? $this->agreement->elsewhere($run, $target, $topic) : [];
        $decision = $this->agreement->decision($run, $target, $topic);
        $asking = $this->agreement->needsApproval($run, $target, $topic)
            ? array_filter($decision->reasons, fn (Reason $reason): bool => $reason->says === Execution::RequireApproval && ! $reason->overruled) : [];
        $sentences = array_values(array_unique(array_map(fn (Reason $reason): string => "„{$reason->rule->sentence}“", [...$asking, ...$unsure])));
        if ($sentences === []) {
            return '';
        }
        $job = $unsure === [] ? null : CompanyContext::run($run->turn->companyId, fn (): ?string => Job::query()->find($target['job_id'])?->title);

        return sprintf(self::ASKED, implode(' a ', $sentences)).($job === null ? '' : sprintf(self::JOB, $job));
    }
}
