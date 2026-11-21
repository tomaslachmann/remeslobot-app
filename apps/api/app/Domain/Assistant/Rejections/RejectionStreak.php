<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\KindedType;
use App\Domain\Proposals\Types\ProposalTypes;
use Illuminate\Database\Eloquent\Builder;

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

    public function __construct(private ProposalTypes $types, private PendingProposals $merged) {}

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
     * Počet zamítnutí `$kind` za sebou u subjektu návrhu `$anchor`, počítaný od něj zpátky: počítají se jen
     * rozhodnutí, která byla vyřízena nejpozději s ním ({@see self::LOOKBACK}), takže výsledek nezávisí na tom,
     * kdy konzument událost zpracuje (dávka, odložená firma, opakování).
     */
    public function of(Proposal $anchor, string $kind): int
    {
        $at = $anchor->settled_at?->format('Y-m-d H:i:s.uP') ?? now()->format('Y-m-d H:i:s.uP');
        $decided = Proposal::query()
            ->where('type', $anchor->type)->where('subject_type', $anchor->subject_type)
            ->whereIn('subject_id', $this->merged->mergedIds(new SubjectRef($anchor->subject_type, $anchor->subject_id)))
            ->whereIn('outcome', [SettlementOutcome::Approved, SettlementOutcome::Declined])
            ->where(fn (Builder $upTo) => $upTo->where('settled_at', '<', $at)->orWhere(fn (Builder $same) => $same->where('settled_at', $at)->where('id', '<=', $anchor->id)))
            ->orderByDesc('settled_at')->orderByDesc('id')->limit(self::LOOKBACK)->get();

        $streak = 0;
        foreach ($decided as $proposal) {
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
