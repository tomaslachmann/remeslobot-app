<?php

namespace App\Domain\Rooms;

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
     * Nejpozdější založení tahu, kterého se vrácení v čase `$returnedAt` může týkat. Čas z události má
     * jen milisekundy: milisekunda navíc, ať konzument najde každý tah, který se podle rezervy zastavil.
     */
    public static function latestOvertaken(CarbonImmutable $returnedAt): CarbonImmutable
    {
        return $returnedAt->addSeconds(self::RESERVE_SECONDS)->addMillisecond();
    }
}
