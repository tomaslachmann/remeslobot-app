<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Obrana do hloubky pro akce, které zprávu pošlou jen po souhlasu řemeslníka: vstup příkazu ze
 * zodpovězeného návrhu místnosti zprávy. Návrh mohl vzniknout ještě v původní místnosti, než
 * se zpráva přiřazením přesunula.
 */
final class MessageApproval
{
    /**
     * @return array<string, mixed>|null `null` = návrh není zodpovězený, je jiného typu nebo žádá jiný příkaz či místnost
     *
     * @throws Rejection
     */
    public static function input(RoomMessage $message, string $proposalId, string $command, string $proposalType): ?array
    {
        $proposals = app(Proposals::class);
        $input = $proposals->approvedInput($proposalId, RoomSubject::NAME, $message->room_id, $command, $proposalType);
        if ($input === null && $message->origin_room_id !== null) {
            $input = $proposals->approvedInput($proposalId, RoomSubject::NAME, $message->origin_room_id, $command, $proposalType);
        }

        return $input;
    }
}
