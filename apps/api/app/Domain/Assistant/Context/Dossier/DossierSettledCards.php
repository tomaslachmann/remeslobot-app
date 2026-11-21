<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jak řemeslník vyřídil karty k subjektu (#1178): co Bára navrhla, co odpověděl a jak to dopadlo. Myšlení, které
 * probudila odpověď na jeho otázku, tu odpověď najde tady, podnět sám nese jen odkaz na událost. Výtah karty je
 * týž jako v historii rozhovoru ({@see CardOutcomes}): znění, odpověď slovy modulu druhu, výsledek, zákazník
 * a zpráva, kterou karta do místnosti dala. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): eval, že Hlídač po odpovědi na svou otázku s ní počítá a neptá se znovu.
 */
final readonly class DossierSettledCards
{
    public function __construct(private CardOutcomes $outcomes) {}

    /**
     * Karty subjektu `$subject` pod kterýmkoli z `$subjectIds` (spojená místa) vyřízené od `$since`, nejvýš
     * `$limit` nejnovějších, od nejstarší. Subjekt, nad kterým návrhy nejsou, nemá nic.
     *
     * @param  list<string>  $subjectIds
     * @return list<array<string, mixed>>
     */
    public function of(?SubjectRef $subject, array $subjectIds, CarbonImmutable $since, int $limit, Timezone $timezone): array
    {
        if ($subject === null) {
            return [];
        }
        /** @var array<string, Proposal> $cards */
        $cards = Proposal::query()
            ->where('subject_type', $subject->type)->whereIn('subject_id', $subjectIds)
            ->where('settled_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('settled_at')->orderByDesc('id')
            ->limit($limit)
            ->get()->reverse()->keyBy('id')->all();
        $outcomes = $this->outcomes->of($cards);

        return array_values(array_map(fn (Proposal $card): array => [
            'id' => $card->id,
            'settled_at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            ...($outcomes[$card->id] ?? []),
        ], $cards));
    }
}
