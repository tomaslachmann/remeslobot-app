<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Access;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Membership;
use Carbon\CarbonImmutable;

/**
 * Přístupy, které Bára nemá a smí je nabídnout (#1634, story #82 část 4: chybějící přístup je otevřená věc, ne pravidlo
 * „kdy se zeptat“; zakladatel 3. 11. 2026 v #77). Je to fakt, ne pokyn: jestli přístup v té situaci nabídnout
 * (`offer_access`), rozhoduje Bára. Udělený přístup tu není a nabídnout se nesmí; odmítnutý nebo vypnutý přístup tu do konce
 * klidu ({@see AccessGrants::SNOOZE_DAYS} dní) také není, ať se na něj neptá dokola. Přístup telefonu je po členech
 * (`user_id` pro `offer_access`), přístup firmy jednou bez člena. Nabídnutý přístup nese `since`, odkdy nabídka trvá. Ve složce člověka, zakázky i firmy: potřeba přístupu
 * vzniká u poptávky stejně jako na poradě.
 */
final readonly class MissingAccessItems implements OpenItemSource
{
    public const string NAME = 'missing_access';

    public function __construct(private AccessGrants $grants) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $missing = [];
        foreach (Membership::activeUserIds() as $userId) {
            foreach ($this->grants->of($userId) as $grant) {
                $member = $grant['scope'] === AccessGrants::SCOPE_MEMBER;
                $key = $grant['kind'].':'.($member ? $userId : '');
                if (isset($missing[$key]) || $grant['state'] === AccessGrants::GRANTED || self::quiet($grant['snoozed_until'], $now)) {
                    continue;
                }
                // Nabídnutý přístup nese, odkdy čeká, ať Bára pozná, že se ptala nedávno (review #2152 L4).
                $since = $grant['state'] === AccessGrants::OFFERED ? ['since' => AccessGrants::changedAt($grant['kind'], $member ? $userId : null)] : [];
                $missing[$key] = ['access' => $grant['kind'], 'state' => $grant['state'], ...$since, ...($member ? ['user_id' => $userId] : [])];
            }
        }

        return array_slice(array_values($missing), 0, $limit);
    }

    /** Platí ještě klid po „Teď ne“ nebo po vypnutí? */
    private static function quiet(?string $snoozedUntil, CarbonImmutable $now): bool
    {
        return $snoozedUntil !== null && CarbonImmutable::parse($snoozedUntil)->greaterThan($now);
    }
}
