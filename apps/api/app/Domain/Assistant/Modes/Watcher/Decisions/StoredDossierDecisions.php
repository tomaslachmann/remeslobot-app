<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

use App\Domain\Assistant\Context\Dossier\DossierDecisions;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use LogicException;

/**
 * Rozhodnutí z `assistant_decisions` (#1092): druh, důvod z výčtu, poznámka a kdy se Bára chtěla
 * podívat znovu. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class StoredDossierDecisions implements DossierDecisions
{
    public function of(string $subjectType, string $subjectId, CarbonImmutable $since, int $limit): array
    {
        $decisions = AssistantDecision::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($limit)
            ->get();

        return array_values($decisions->reverse()->map(fn (AssistantDecision $decision): array => [
            'decided_at' => self::time($decision->created_at),
            'kind' => $decision->kind->value,
            'reason' => $decision->reason->value,
            'note' => $decision->note,
            'look_again_at' => $decision->revisit_at,
        ])->all());
    }

    private static function time(mixed $value): CarbonImmutable
    {
        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : throw new LogicException('Rozhodnutí nemá čas vzniku.');
    }
}
