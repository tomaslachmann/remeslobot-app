<?php

namespace App\Domain\Rooms\Screening\TeamMember;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Rooms\Screening\SenderScreen;
use Illuminate\Support\Facades\DB;

/**
 * Číslo aktivního člena firmy: řemeslník ani jeho lidé se nezaloží jako zákazník (#237).
 * Telefony uživatelů jsou pod uživatelskou RLS, proto se ptá úzké funkce `SECURITY DEFINER`
 * `find_member_id_by_phone`, která zná jen ověřená čísla členů firmy z kontextu.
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
            && DB::scalar('select public.find_member_id_by_phone(?)', [$sender->value]) !== null;
    }
}
