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
 * nad místnostmi téže srážky dvě karty nezaloží.
 *
 * TODO(#352): otázku srážky z kódu (`TradesmanQuestions`, subjekt termín) tohle nevidí; část 4 ji ruší.
 */
final readonly class PendingResolutions
{
    /** Nejstarší čekající karta řešení srážky, která nese termín `$appointmentId` nebo `$otherId`; ve firmě z kontextu. */
    public function of(string $appointmentId, string $otherId): ?Proposal
    {
        $ids = [$appointmentId, $otherId];

        return Proposal::query()
            ->where('type', 'question')
            ->where('status', ProposalStatus::Pending->value)
            ->where('payload->kind', CollisionResolutionContent::NAME)
            ->where(fn (Builder $query) => $query->whereIn('payload->appointment_id', $ids)->orWhereIn('payload->other_appointment_id', $ids))
            ->orderBy('created_at')
            ->first();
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
}
