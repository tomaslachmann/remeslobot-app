<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\KindedType;
use App\Domain\Proposals\Types\ProposalTypes;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kolik návrhů téhož druhu řemeslník k subjektu zahodil za sebou (#228). Počítají se jeho rozhodnutí: schválení
 * řadu přeruší, zamítnutí ji prodlouží. Stažení, nezodpovězené a neprovedené návrhy žádné rozhodnutí nejsou, řadu
 * nemění. Subjekt se čte i přes spojená místa ({@see PendingProposals::mergedIds()}). Druh určuje modul
 * návrhu ({@see KindedType}), text se nečte. Totéž počítání slouží samovypnutí dohody: řada kroků podle téže verze
 * dohody ({@see self::ofAgreement()}, #1219). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class RejectionStreak
{
    /** Tolik rozhodnutí nejnovějších návrhů se prohlíží; řada dlouhá 3 se pozná v prvních pár. */
    private const int LOOKBACK = 60;

    public function __construct(private ProposalTypes $types, private PendingProposals $merged, private EventLog $log) {}

    /** Český popis druhu návrhu `$proposal` pro řemeslníka, nebo `null`, když ho druh nemá. */
    public function labelOf(Proposal $proposal): ?string
    {
        return $this->types->kindLabelOf($proposal);
    }

    /** Druh návrhu `$proposal`, nebo `null`, když druh nemá. */
    public function kindOf(Proposal $proposal): ?string
    {
        return $this->types->kindOf($proposal);
    }

    /**
     * Počet zamítnutí `$kind` za sebou u subjektu návrhu `$anchor`, počítaný od události jeho vyřízení `$settled`
     * zpátky: počítají se jen rozhodnutí, jejichž událost vyřízení v logu nepředchází ta jeho ({@see self::LOOKBACK}),
     * takže výsledek nezávisí na tom, kdy konzument událost zpracuje (dávka, odložená firma, opakování). Pořadí
     * dává `seq` logu, ne čas: ten je u vyřízení na sekundy.
     */
    public function of(Proposal $anchor, StoredEvent $settled, string $kind): int
    {
        $subject = new SubjectRef($anchor->subject_type, $anchor->subject_id);
        $decided = SettledCards::ofSubject($subject, $this->merged->mergedIds($subject))->where('type', $anchor->type);

        return $this->count($decided, $settled, fn (Proposal $proposal) => $this->kindOf($proposal) === $kind);
    }

    /**
     * Počet zamítnutých kroků za sebou, které vznikly podle téže verze dohody jako `$anchor` (#1219), u kteréhokoli
     * subjektu a druhu návrhu; stejné počítání jako {@see self::of()}. Karta bez odkazu na dohodu má nulu.
     */
    public function ofAgreement(Proposal $anchor, StoredEvent $settled): int
    {
        if ($anchor->rule_version_id === null) {
            return 0;
        }

        return $this->count(SettledCards::ofCompany()->where('rule_version_id', $anchor->rule_version_id), $settled, fn (Proposal $proposal) => true);
    }

    /**
     * Zamítnutí za sebou mezi rozhodnutími `$cards` (vyřízené karty, nejnovější první, {@see SettledCards}), která propustí
     * `$counts`, od vyřízení `$settled` zpátky.
     *
     * @param  Builder<Proposal>  $cards
     * @param  Closure(Proposal): bool  $counts
     */
    private function count(Builder $cards, StoredEvent $settled, Closure $counts): int
    {
        $decided = $cards->whereIn('outcome', [SettlementOutcome::Approved, SettlementOutcome::Declined])
            ->limit(self::LOOKBACK)->get()->keyBy('id');
        $seqs = array_map(fn (StoredEvent $event) => $event->seq, $this->log->latestOf(ProposalSettled::class, array_values(array_map(strval(...), $decided->keys()->all()))));
        $upTo = $decided->filter(fn (Proposal $proposal) => ($seqs[$proposal->id] ?? PHP_INT_MAX) <= $settled->seq)
            ->sortByDesc(fn (Proposal $proposal) => $seqs[$proposal->id] ?? PHP_INT_MAX);

        $streak = 0;
        foreach ($upTo as $proposal) {
            if (! $counts($proposal)) {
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
