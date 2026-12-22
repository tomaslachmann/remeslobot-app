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
 * karty tu není. Volá se před udělením přístupu ({@see GrantAccess}): podle výsledku se pozná, jestli se Bára o udělení dozví
 * z karty (#2204). Kdo z nich přístup zapíše první, je jedno, druhý už jen potvrdí stav.
 */
final readonly class OpenAccessOffer
{
    /** Odpověď, kterou už dal někdo jiný (druhé zařízení, ťuknutí současně s vypínačem): karta je vyřízená. */
    private const string ALREADY_DECIDED = 'already_decided';

    public function __construct(private Proposals $proposals) {}

    /**
     * Vyřídí kartu nabídky přístupu `$access` v rozhovoru člena `$actor`, když čeká. Vrátí, jestli je karta vyřízená,
     * takže se Bára o udělení dozví z jejího výsledku; bez karty nebo po neúspěšné odpovědi `false`. Klíč odpovědi je odvozený
     * od klíče požadavku z telefonu, ať opakování požadavku kartu nevyřizuje podruhé.
     * Selhání odpovědi na kartu z jiného důvodu než „už vyřízeno“ (třeba druh přístupu, který karta povolit neumí) se jen
     * zaloguje: přístup se udělí i tak a karta čeká dál.
     */
    public function allowed(Actor $actor, string $access, string $idempotencyKey): bool
    {
        $id = $this->card((string) $actor->id, $access);
        if ($id === null) {
            return false;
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

            return false;
        }

        return true;
    }

    private function card(string $userId, string $access): ?string
    {
        $id = Proposal::query()->where('group_key', AccessOfferContent::groupKey($userId, $access))
            ->whereIn('status', ProposalStatus::open())->value('id');

        return is_string($id) ? $id : null;
    }
}
