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
    public function of(string $subjectType, array $subjectIds, CarbonImmutable $since, int $limit): array
    {
        $decisions = AssistantDecision::query()
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', $subjectIds)
            // Okamžik s posunem pásma: Carbon bez něj by databáze vzala jako UTC.
            ->where('created_at', '>=', $since->format('Y-m-d H:i:s.uP'))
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

    public function sinceLast(string $exceptType, CarbonImmutable $now, CarbonImmutable $fallbackSince, int $limit): array
    {
        $until = $now->format('Y-m-d H:i:s.uP');
        $last = AssistantDecision::query()->where('subject_type', $exceptType)->where('created_at', '<=', $until)->max('created_at');
        $since = is_string($last) ? CarbonImmutable::parse($last) : $fallbackSince;

        return array_values(AssistantDecision::query()
            ->where('subject_type', '!=', $exceptType)
            ->whereIn('kind', [DecisionKind::Silent->value, DecisionKind::Revisit->value])
            ->where('created_at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '<=', $until)
            ->orderBy('created_at')->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (AssistantDecision $decision): array => [
                'subject_type' => $decision->subject_type,
                'subject_id' => $decision->subject_id,
                'decision' => [
                    'decided_at' => self::time($decision->created_at),
                    'kind' => $decision->kind->value,
                    'reason' => $decision->reason->value,
                    'note' => $decision->note,
                    'look_again_at' => $decision->revisit_at,
                ],
            ])->all());
    }

    private static function time(mixed $value): CarbonImmutable
    {
        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : throw new LogicException('Rozhodnutí nemá čas vzniku.');
    }
}
