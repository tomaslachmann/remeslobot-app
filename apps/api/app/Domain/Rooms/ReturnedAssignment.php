<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Rooms\Internal\RoomRecords;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Předběhlo vrácení přiřazení tah nad cílovou místností (#692)? Jediné místo téhle kontroly pro
 * tah i pro zařazení jeho odpovědi.
 *
 * Čas vrácení se zapisuje před commitem, takže tah založený těsně po něm ještě může číst zprávy,
 * které se vracejí. Proto rezerva. Platí jen do chvíle, kdy vrácení převzal konzument: událost vidí až
 * po commitu, tah založený potom čte už jen to, co v místnosti zbylo, a stavět ho není proč.
 */
final class ReturnedAssignment
{
    /** Kód odmítnutí zápisu z tahu, který vrácení přiřazení předběhlo: odpověď (#692) i poptávka (#738). */
    public const string REFUSED = 'assignment_returned';

    private const int RESERVE_SECONDS = 1;

    public static function overtook(string $roomId, string $turnId): bool
    {
        if (! Str::isUuid($turnId)) {
            return false;
        }
        $reserve = self::RESERVE_SECONDS;

        return Room::query()->whereKey($roomId)->whereExists(fn (Builder $turn) => $turn->selectRaw('1')->from('assistant_turns')
            ->where('assistant_turns.id', $turnId)
            ->whereColumn('assistant_turns.subject_id', 'rooms.id')
            ->whereRaw("assistant_turns.created_at <= rooms.assignment_returned_at + interval '{$reserve} second'")
            ->where(fn (Builder $open) => $open->whereNull('rooms.assignment_return_settled_at')
                ->orWhereColumn('assistant_turns.created_at', '<', 'rooms.assignment_return_settled_at')))
            ->exists();
    }

    /**
     * Zápis z tahu `$turnId` nad místností `$roomId` pod zámkem místnosti, který drží i vrácení přiřazení:
     * vrácení je buď hotové a tah, který předběhlo, nic nezapíše, nebo počká, až zápis doběhne, a jeho
     * konzument ho uvidí (poptávka z tahu, #738).
     *
     * @throws Rejection
     */
    public static function refuseOvertaken(ActionContext $context, string $roomId, string $turnId): void
    {
        RoomRecords::lock($context, AggregateLookup::find(Room::class, $roomId));
        if (self::overtook($roomId, $turnId)) {
            throw new Rejection(self::REFUSED, 'Přiřazení se mezitím vrátilo, tah už neplatí.');
        }
    }

    /**
     * Nejpozdější založení tahu, kterého se vrácení v čase `$returnedAt` může týkat. Čas z události má
     * jen milisekundy: milisekunda navíc, ať konzument najde každý tah, který se podle rezervy zastavil.
     */
    public static function latestOvertaken(CarbonImmutable $returnedAt): CarbonImmutable
    {
        return $returnedAt->addSeconds(self::RESERVE_SECONDS)->addMillisecond();
    }
}
