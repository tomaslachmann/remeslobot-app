<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Oznámení řemeslníkovi k věci, která patří zakázce, nebo jen člověku: u zakázky, bez ní v jeho místnosti (#1885).
 * Port pro jiné domény (chybějící PDF dokladu a dokumentu), ať druh návrhu ani subjekty neznají.
 */
final class JobOrRoomNotice
{
    /** `null`, když věc nemá zakázku a člověk místnost: oznámení není kam dát. */
    public static function proposal(?string $jobId, ?string $roomId, string $text, string $key): ?RaiseProposal
    {
        $subject = match (true) {
            $jobId !== null => [JobSubject::NAME, $jobId],
            $roomId !== null => [RoomSubject::NAME, $roomId],
            default => null,
        };

        return $subject === null ? null : new RaiseProposal(NoticeType::NAME, $subject[0], $subject[1], ['text' => $text], $key);
    }
}
