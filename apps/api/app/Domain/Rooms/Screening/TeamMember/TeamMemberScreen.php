<?php

namespace App\Domain\Rooms\Screening\TeamMember;

use App\Domain\Company\Membership;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Rooms\Screening\SenderScreen;

/**
 * Číslo aktivního člena firmy: řemeslník ani jeho lidé se nezaloží jako zákazník (#237).
 * Číslo pozná {@see Membership::userIdByPhone()}: jen ověřená čísla aktivních členů firmy z kontextu.
 *
 * TODO(#237): zpráva člena se dnes jen zahodí (nic se neuloží, adaptér dostane `team_member`).
 * Jestli ji má něco zpracovat, čeká na rozhodnutí zakladatele (otevřená otázka 2 v PR #1352).
 */
final readonly class TeamMemberScreen implements SenderScreen
{
    public const string NAME = 'team_member';

    public function name(): string
    {
        return self::NAME;
    }

    public function excludes(Identifier $sender, ?string $recipientUserId): bool
    {
        return $sender->type === PhoneType::NAME
            && Membership::userIdByPhone($sender->value) !== null;
    }
}
