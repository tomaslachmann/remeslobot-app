<?php

namespace App\Domain\Proposals\Types\Question\Contents\AccessOffer;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;

/**
 * Čekající karta nabídky přístupu, když řemeslník přístup povolí v Účtu (#1636, zakladatel 21. 12. 2026: „zapnutí z Účtu
 * zároveň vyřídí čekající kartu“). Karta se vyřídí stejnou odpovědí jako ťuknutí na „Povolit“ (`Proposals::answer`), takže
 * ji vyřídí tentýž příkaz ({@see GrantAccessCommand}) a v rozhovoru je vyřízená jako po ťuknutí; druhá cesta k vyřízení
 * karty tu není. Volá se až po udělení přístupu ({@see GrantAccess}), proto příkaz karty už jen potvrdí stav.
 */
final readonly class OpenAccessOffer
{
    /** Odpověď, kterou už dal někdo jiný (druhé zařízení, ťuknutí současně s vypínačem): přístup je udělený, karta je vyřízená. */
    private const string ALREADY_DECIDED = 'already_decided';

    public function __construct(private Proposals $proposals) {}

    /**
     * Vyřídí kartu nabídky přístupu `$access` v rozhovoru člena `$actor`, když čeká; bez karty nic. Klíč odpovědi je odvozený
     * od klíče požadavku z telefonu, ať opakování požadavku kartu nevyřizuje podruhé.
     * Přístup je v tu chvíli už udělený, takže selhání odpovědi na kartu z jiného důvodu než „už vyřízeno“ se jen zaloguje:
     * telefon nedostane chybu u přístupu, který platí, a karta se vyřídí při dalším zapnutí nebo ťuknutí.
     */
    public function allowed(Actor $actor, string $access, string $idempotencyKey): void
    {
        $id = Proposal::query()->where('group_key', AccessOfferContent::groupKey((string) $actor->id, $access))
            ->whereIn('status', ProposalStatus::open())->value('id');
        if (! is_string($id)) {
            return;
        }
        try {
            $answered = $this->proposals->answer($actor, $id, ['option' => AccessOfferContent::ALLOW], $idempotencyKey.':card');
            $code = $answered->ok() ? null : $answered->rejectionCode($answered->outcome->value);
        } catch (ModelNotFoundException) {
            // Karta, kterou člen nevidí (cizí rozhovor): akce ji odmítne jako neexistující.
            $code = 'not_found';
        }
        if ($code !== null && $code !== self::ALREADY_DECIDED) {
            Log::warning('Zapnutí přístupu z Účtu nevyřídilo kartu nabídky.', ['proposal' => $id, 'access' => $access, 'code' => $code]);
        }
    }
}
