<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Čekající návrh řešení srážky klíčovaný srážkou, ne místností (review #1322 S2): srážka má dva zákazníky a dvě
 * místnosti, takže myšlení nad místností kteréhokoli z nich musí vidět kartu, kterou k téže srážce založilo
 * myšlení nad druhou. Karta patří ke srážce, když nese kterýkoli z obou termínů; cizí karta termínu v místnosti
 * (`work_date` k jiné zakázce) řešení srážky neblokuje.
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
}
