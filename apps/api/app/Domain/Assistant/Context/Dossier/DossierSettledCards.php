<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalWording;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jak řemeslník vyřídil karty k subjektu (#1178): co Bára navrhla, co odpověděl a jak to dopadlo. Myšlení, které
 * probudila odpověď na jeho otázku, tu odpověď najde tady, podnět sám nese jen odkaz na událost. Znění a odpověď
 * dá {@see ProposalWording} stejně jako výtahu v historii rozhovoru; slova zákazníka bez obalu ne. Kód text
 * nečte, jen vybírá pole. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): eval, že Hlídač po odpovědi na svou otázku s ní počítá a neptá se znovu.
 */
final readonly class DossierSettledCards
{
    public function __construct(private ProposalWording $wording) {}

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
        $cards = Proposal::query()
            ->where('subject_type', $subject->type)->whereIn('subject_id', $subjectIds)
            ->where('settled_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('settled_at')->orderByDesc('id')
            ->limit($limit)
            ->get()->reverse();

        return array_values($cards->map(fn (Proposal $card): array => array_filter([
            'id' => $card->id,
            'type' => $card->type,
            'settled_at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            'text' => $this->wording->of($card),
            'answer' => $this->wording->answer($card),
            'result' => $card->outcome?->value,
        ], fn (?string $value) => $value !== null))->all());
    }
}
