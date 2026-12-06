<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Výběry návrhů firmy z kontextu, které vidí uživatel z `UserContext`: všechny návrhy firmy, ne jen ty z jednoho
 * rozhovoru (zakladatel 4. 11. 2026 v #220), kromě návrhů ze soukromého rozhovoru jiného uživatele (rozhodnutí
 * manažera k PR #460). Čtou se přes {@see Proposals}.
 */
final readonly class VisibleProposals
{
    public function __construct(private ProposalSubjects $subjects, private ProposalTypes $types) {}

    /**
     * Návrhy firmy z kontextu kromě těch ze soukromého rozhovoru jiného uživatele než z `UserContext`.
     *
     * @return Builder<Proposal>
     */
    public function visible(): Builder
    {
        $user = UserContext::current();

        return Proposal::query()->where(fn (Builder $query) => $query->whereNotIn('subject_type', $this->subjects->ownedBySubjectUser())
            ->when($user !== null && Str::isUuid($user), fn (Builder $query) => $query->orWhere('subject_id', $user)));
    }

    /**
     * Viditelné návrhy, které jsou ve stavu k rozhodnutí (čekající i s nabídkou zrušení), i oznámení, která jen informují
     * ({@see InformsOnly}) a čekají, až je aplikace ukáže.
     *
     * @return Builder<Proposal>
     */
    public function pending(): Builder
    {
        return $this->visible()->whereIn('status', ProposalStatus::open());
    }

    /**
     * Jen oznámení, která jen informují a ještě čekají, až je aplikace ukáže: Bára o nich ví, ale nečekají na nic.
     *
     * @return Builder<Proposal>
     */
    public function informing(): Builder
    {
        $types = $this->types->informing();

        return $this->pending()->where(function (Builder $any) use ($types): void {
            $any->whereRaw('false');
            foreach ($types as $type) {
                $any->orWhere(fn (Builder $informing) => $type->informing($informing));
            }
        });
    }

    /**
     * Jako {@see pending()} bez oznámení, která jen informují: na nich nic nevisí, takže nejsou čekající věc (#1822,
     * zakladatel 6. 12. 2026: „Ne, stačí zobrazit“). Platí i pro staré oznámení, které ještě stojí ve stavu čekající.
     *
     * @return Builder<Proposal>
     */
    public function open(): Builder
    {
        $query = $this->pending();
        foreach ($this->types->informing() as $type) {
            $query->whereNot(fn (Builder $informing) => $type->informing($informing));
        }

        return $query;
    }
}
