<?php

namespace App\Domain\Proposals\Types\Question\Contents\CollisionResolution;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * Čekající návrh řešení srážky klíčovaný srážkou, ne místností (review #1322 S2): srážka má dva zákazníky a dvě
 * místnosti, takže myšlení nad místností kteréhokoli z nich musí vidět kartu, kterou k téže srážce založilo
 * myšlení nad druhou. Karta blokuje návrh, který nese kterýkoli z jejích dvou termínů (rozhodnutí orchestrátora
 * k review #1322 kolo 2, L2: u tří zákazníků na jeden čas nevzniknou dvě protichůdné karty); cizí karta termínu
 * v místnosti (`work_date` k jiné zakázce) řešení srážky neblokuje.
 *
 * Nástroj se ptá předem ({@see self::of()}), ať model dostane čekající kartu. Založení karty to ověří znovu pod
 * zámkem řádků obou termínů v transakci založení ({@see self::requireNoneLocked()}), takže dva souběžné myslící tahy
 * nad místnostmi téže srážky dvě karty nezaloží. Otázku srážky z kódu od části 4a nic nezakládá (#352).
 */
final readonly class PendingResolutions
{
    /** Nejstarší čekající karta řešení srážky, která nese termín `$appointmentId` nebo `$otherId`; ve firmě z kontextu. */
    public function of(string $appointmentId, string $otherId): ?Proposal
    {
        return self::carrying($appointmentId, $otherId)->where('status', ProposalStatus::Pending->value)->orderBy('created_at')->first();
    }

    /**
     * Řeší srážku termínů `$appointmentId` a `$otherId` karta? Čekající karta, nebo karta, se kterou řemeslník souhlasil
     * a jejíž řešení exekutor ještě nevyřídil (`settled_at` je prázdné): provádí ho konzument logu (`ProposalExecutor`)
     * až po odpovědi, takže mezi souhlasem a prvním krokem srážka ještě stojí, ale je rozhodnutá (review #1345, kolo 2,
     * L1). Stažená, odmítnutá ani vyřízená karta srážku neřeší; vyřízené řešení srážku samo ukončí, a když selhalo,
     * srážka stojí dál (kolo 1, L2). Ve firmě z kontextu.
     */
    public function resolving(string $appointmentId, string $otherId): bool
    {
        return self::carrying($appointmentId, $otherId)
            ->where(fn (Builder $query) => $query->where('status', ProposalStatus::Pending->value)->orWhere(fn (Builder $query) => $query
                ->where('status', ProposalStatus::Answered->value)
                ->where('answer->option', CollisionResolutionContent::ACCEPT)
                ->whereNull('settled_at')))
            ->exists();
    }

    /**
     * V transakci založení zamkne řádky obou termínů (`FOR NO KEY UPDATE` jako zamčený agregát, v pořadí ID,
     * ať se souběžná založení nezablokují navzájem) a odmítne, když k některému z nich karta už čeká.
     *
     * @throws Rejection `already_pending` s ID čekající karty ({@see RaiseProposal::ALREADY_PENDING})
     */
    public function requireNoneLocked(string $appointmentId, string $otherId): void
    {
        $ids = [$appointmentId, $otherId];
        sort($ids);
        Appointment::query()->whereIn('id', $ids)->orderBy('id')->lock('for no key update')->get();
        $card = $this->of($appointmentId, $otherId);
        if ($card !== null) {
            throw new Rejection(RaiseProposal::ALREADY_PENDING, 'K jednomu z těch termínů už čeká karta řešení srážky.', ['pending_proposal_id' => $card->id]);
        }
    }

    /**
     * Karty řešení srážky, které nesou termín `$appointmentId` nebo `$otherId` (kterýkoli z obou, viz popis třídy).
     *
     * @return Builder<Proposal>
     */
    private static function carrying(string $appointmentId, string $otherId): Builder
    {
        $ids = [$appointmentId, $otherId];

        return Proposal::query()
            ->where('type', 'question')
            ->where('payload->kind', CollisionResolutionContent::NAME)
            ->where(fn (Builder $query) => $query->whereIn('payload->appointment_id', $ids)->orWhereIn('payload->other_appointment_id', $ids));
    }
}
