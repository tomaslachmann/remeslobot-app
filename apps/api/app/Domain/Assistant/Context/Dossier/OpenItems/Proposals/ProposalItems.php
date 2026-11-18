<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Proposals;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\ProposalWording;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Co Bára řemeslníkovi k subjektu navrhla a on ještě nerozhodl (CONTEXT: Návrh), nejdéle čekající
 * první, i ze spojených míst ({@see PendingProposals::ofMerged()}). Nese i jejich znění, jak ho Bára napsala
 * ({@see ProposalWording}); slova zákazníka bez obalu ne (#1158, review #1177 S1-2).
 */
final readonly class ProposalItems implements OpenItemSource
{
    public const string NAME = 'waiting_for_tradesman';

    public function __construct(private PendingProposals $pending, private ProposalTypes $types, private ProposalWording $wording) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $subject = $focus['proposal_subject'];
        if ($subject === null) {
            return [];
        }
        $pending = array_merge(...array_map(fn (string $type) => $this->pending->ofMerged($subject, $type), $this->types->names()));
        usort($pending, fn (Proposal $a, Proposal $b) => [$a->created_at, $a->id] <=> [$b->created_at, $b->id]);
        $timezone = Company::current()->timezone;

        return array_map(fn (Proposal $proposal) => [
            'id' => $proposal->id,
            'type' => $proposal->type,
            'waiting_since' => IsoTimeRange::instantIn($proposal->created_at ?? $now, $timezone),
            ...(($text = $this->wording->of($proposal)) !== null ? ['text' => $text] : []),
        ], array_slice($pending, 0, $limit));
    }
}
