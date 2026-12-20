<?php

namespace App\Domain\AccessGrants\Kinds\Calendar;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\ForgetsData;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\ActionContext;
use App\Domain\Calendar\Entries\BusyTime\BusyTimeEntries;
use App\Domain\Calendar\Stored\BusyTime\MemberBusyTime;
use App\Domain\Company\Membership;

/** Kalendář telefonu: patří členovi, který ho dal; po odebrání zmizí obsazené časy z vnějšího kalendáře. */
final readonly class CalendarAccess implements AccessKind, ForgetsData, GrantsOnCard
{
    public const string NAME = 'calendar';

    public function name(): string
    {
        return self::NAME;
    }

    public function holder(string $userId): string
    {
        return $userId;
    }

    public function forget(ActionContext $context, ?string $holder): void
    {
        $membership = $holder === null ? null : Membership::activeFor($holder);
        if ($membership === null) {
            return;
        }
        // Obsazeno z věty řemeslníka je jeho vlastní zápis, ne data z kalendáře telefonu: zůstává.
        MemberBusyTime::query()->where('membership_id', $membership->id)->where('source', '!=', BusyTimeEntries::SAID)->delete();
    }
}
