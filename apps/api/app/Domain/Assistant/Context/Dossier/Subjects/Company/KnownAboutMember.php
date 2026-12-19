<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Company;

use App\Domain\Company\Membership;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;

/**
 * Co Bára o řemeslníkovi, se kterým mluví, ještě nemá (#1647, „co mě řemeslník ještě nenaučil“): jestli si řekl oslovení
 * v rozhovoru (`salutation`), jestli má výchozí místo, odkud vyjíždí (`home_base`), a jestli má zařízení s push tokenem
 * (`push_token`, bez něj jí oznámení nedojde). Jen ano/ne, žádné adresy ani jména. Patří k `known_so_far` tahu řemeslníka
 * ({@see KnownSoFar} nese totéž za firmu), porada ve složce firmy žádného člena nemá, proto ji nedostane. Tykání či
 * vykání tu není: má výchozí hodnotu, takže se nepozná, jestli o něm řemeslník rozhodl. Čte ve firmě z `CompanyContext::run()`
 * volajícího; zařízení čte pod uživatelskou RLS.
 */
final readonly class KnownAboutMember
{
    /**
     * @param  Membership  $member  aktivní členství, se kterým Bára mluví (načetl ho už tah, `ConversationOwner::membership()`)
     * @return array{salutation: bool, home_base: bool, push_token: bool}
     */
    public function of(Membership $member): array
    {
        $userId = $member->user_id;

        return [
            'salutation' => $member->salutation !== null,
            'home_base' => $member->homeBase() !== null,
            'push_token' => UserContext::run($userId, fn () => DB::table('devices')->where('user_id', $userId)->whereNotNull('push_token')->exists()),
        ];
    }
}
