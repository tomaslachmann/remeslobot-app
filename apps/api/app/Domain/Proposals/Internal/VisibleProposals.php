<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Company\Company;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Authorization\Inform;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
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
     * Viditelné návrhy ve stavu k rozhodnutí (čekající i s nabídkou zrušení), i oznámení, která jen informují.
     *
     * @return Builder<Proposal>
     */
    private function undecided(): Builder
    {
        return $this->visible()->whereIn('status', ProposalStatus::open());
    }

    /**
     * Návrhy, na kterých něco visí ({@see undecided()}), bez oznámení, která jen informují ({@see InformsOnly}): na nich
     * nic nevisí, takže nejsou čekající věc (#1822, zakladatel 6. 12. 2026: „Ne, stačí zobrazit“). Platí i pro staré
     * oznámení, které ještě stojí ve stavu čekající.
     *
     * @return Builder<Proposal>
     */
    public function open(): Builder
    {
        $query = $this->undecided();
        foreach ($this->types->informing() as $type) {
            $query->whereNot(fn (Builder $informing) => $type->informing($informing));
        }

        return $query;
    }

    /**
     * Oznámení, která jen informují a jsou čerstvá ({@see Listing::freshSince()}) a nestažená. Oznámení, o kterém řemeslník
     * vědět nechce ({@see Inform::Log}), je jen v deníku: nevidí ho aplikace, push, Bára v rozhovoru ani
     * večerní porada. Oznámení se nepotvrzují nikým a ničím: stav `answered` (starý klient poslal „Dobře.“) je z výběru
     * nevyřazuje, zestárnou samy.
     *
     * @return Builder<Proposal>
     */
    public function informing(): Builder
    {
        $types = $this->types->informing();

        return $this->visible()->where('inform', '<>', Inform::Log)->where('status', '<>', ProposalStatus::Withdrawn)->where('created_at', '>=', Listing::freshSince())
            ->where(function (Builder $any) use ($types): void {
                $any->whereRaw('false');
                foreach ($types as $type) {
                    $any->orWhere(fn (Builder $informing) => $type->informing($informing));
                }
            });
    }

    /**
     * Čekající návrhy i čerstvá oznámení: výběr pro výpis v aplikaci, push a soudce evalů.
     *
     * @return Builder<Proposal>
     */
    public function pending(): Builder
    {
        return $this->visible()->where(fn (Builder $any) => $any->whereIn('id', $this->open()->select('id'))->orWhereIn('id', $this->informing()->select('id')));
    }

    /**
     * Karty, které ve dni `$date` firmy z kontextu vyřídil člen `$userId` (ťuknutím, větou v rozhovoru nebo dohodou, která
     * jedná za něj; `answered_by` je on), od nejstarší, ze stejného výběru jako {@see visible()}. Pro stopu vyřízené karty
     * v aplikaci: karta po vyřízení z výpisu otevřených zmizí. Kartu vyřízenou kolegou ani stažení tu nejsou.
     *
     * @return list<Proposal>
     */
    public function decidedOn(LocalDate $date, string $userId): array
    {
        $day = Company::current()->timezone->days($date, $date);

        return array_values($this->visible()->where('status', ProposalStatus::Answered)->where('answered_by', $userId)
            ->where('answered_at', '>=', $day->start)->where('answered_at', '<', $day->end)
            ->orderBy('answered_at')->orderBy('id')->get()->all());
    }
}
