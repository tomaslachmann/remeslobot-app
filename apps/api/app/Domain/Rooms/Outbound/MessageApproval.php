<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Obrana do hloubky pro akce, které zprávu pošlou jen po souhlasu řemeslníka: vstup příkazu ze
 * zodpovězeného návrhu místnosti zprávy. Návrh mohl vzniknout ještě v původní místnosti, než
 * se zpráva přiřazením přesunula, nebo v kterékoli místnosti, která do místnosti zprávy přes přesměrování vede:
 * po dvojím přesunu A→B→C (přiřazení, pak sloučení lidí, #1112) zůstane `origin_room_id` A a návrh je v B.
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
        $rooms = array_unique([...RoomRedirect::merged($message->room_id), ...($message->origin_room_id === null ? [] : [$message->origin_room_id])]);
        foreach ($rooms as $roomId) {
            if (($input = $proposals->approvedInput($proposalId, RoomSubject::NAME, $roomId, $command, $proposalType)) !== null) {
                return $input;
            }
        }

        return null;
    }
}
