<?php

namespace App\Domain\CustomerPortal\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\CustomerPortal\Actions\RevokePortalLink;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro odkazy do portálu (#1569, review #2179): odvolá platné odkazy, jejichž je příjemcem
 * (na člověka i na zakázku, kde je zákazníkem nebo kontaktní osobou, i ty vydané sloučenému), a odkazy kontaktních
 * osob na jeho zakázky: stránka zakázky by jim dál ukazovala jeho nabídky a doklady. Odvolání je stejné jako na
 * pokyn řemeslníka ({@see RevokePortalLink}): odkaz ukáže výzvu napsat řemeslníkovi a vrátit nejde. Řádek odkazu
 * zůstane, nese jen otisk tokenu.
 *
 * Zakázky se zamykají před odkazy; vydání odkazu drží zakázku sdíleně, takže odkaz vydaný během výmazu krok uvidí.
 */
final readonly class PortalLinksErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'portal_links';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->lock('for no key update')->pluck('id')->all();
        $links = PortalLink::query()->whereNull('revoked_at')
            ->where(fn (Builder $link) => $link->whereIn('person_id', $personIds)->orWhereIn('job_id', $jobIds))
            ->orderBy('id')->get(['id']);
        foreach ($links as $link) {
            // Vnitřek akce, ne `Actions::run`: odvolání je součást běžícího výmazu a jeho záznamu příkazu.
            (new RevokePortalLink($link->id))->handle($context);
        }
    }
}
