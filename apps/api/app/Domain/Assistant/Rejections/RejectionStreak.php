<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\KindedType;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Kolik návrhů téhož druhu řemeslník k subjektu zahodil za sebou (#228). Počítají se jeho rozhodnutí: schválení
 * řadu přeruší, zamítnutí ji prodlouží. Stažení, nezodpovězené a neprovedené návrhy žádné rozhodnutí nejsou, řadu
 * nemění. Subjekt se čte i přes spojená místa ({@see PendingProposals::mergedIds()}). Druh určuje modul
 * návrhu ({@see KindedType}), text se nečte. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class RejectionStreak
{
    /** Tolik rozhodnutí nejnovějších návrhů se prohlíží; řada dlouhá 3 se pozná v prvních pár. */
    private const int LOOKBACK = 60;

    public function __construct(private ProposalTypes $types, private PendingProposals $merged, private EventLog $log) {}

    /** Český popis druhu návrhu `$proposal` pro řemeslníka, nebo `null`, když ho druh nemá. */
    public function labelOf(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof KindedType ? $type->kindLabel($proposal) : null;
    }

    /** Druh návrhu `$proposal`, nebo `null`, když druh nemá. */
    public function kindOf(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof KindedType ? $type->kind($proposal) : null;
    }

    /**
     * Počet zamítnutí `$kind` za sebou u subjektu návrhu `$anchor`, počítaný od události jeho vyřízení `$settled`
     * zpátky: počítají se jen rozhodnutí, jejichž událost vyřízení v logu nepředchází ta jeho ({@see self::LOOKBACK}),
     * takže výsledek nezávisí na tom, kdy konzument událost zpracuje (dávka, odložená firma, opakování). Pořadí
     * dává `seq` logu, ne čas: ten je u vyřízení na sekundy.
     */
    public function of(Proposal $anchor, StoredEvent $settled, string $kind): int
    {
        $decided = Proposal::query()
            ->where('type', $anchor->type)->where('subject_type', $anchor->subject_type)
            ->whereIn('subject_id', $this->merged->mergedIds(new SubjectRef($anchor->subject_type, $anchor->subject_id)))
            ->whereIn('outcome', [SettlementOutcome::Approved, SettlementOutcome::Declined])
            ->orderByDesc('settled_at')->orderByDesc('id')->limit(self::LOOKBACK)->get()->keyBy('id');
        $seqs = array_map(fn (StoredEvent $event) => $event->seq, $this->log->latestOf(ProposalSettled::class, array_values(array_map(strval(...), $decided->keys()->all()))));
        $upTo = $decided->filter(fn (Proposal $proposal) => ($seqs[$proposal->id] ?? PHP_INT_MAX) <= $settled->seq)
            ->sortByDesc(fn (Proposal $proposal) => $seqs[$proposal->id] ?? PHP_INT_MAX);

        $streak = 0;
        foreach ($upTo as $proposal) {
            if ($this->kindOf($proposal) !== $kind) {
                continue;
            }
            if ($proposal->outcome !== SettlementOutcome::Declined) {
                break;
            }
            $streak++;
        }

        return $streak;
    }
}
