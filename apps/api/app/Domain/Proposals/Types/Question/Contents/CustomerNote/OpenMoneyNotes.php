<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\QuestionType;
use Illuminate\Database\Eloquent\Builder;

/**
 * Poznámka zákazníka o penězích, kterou řemeslník ještě nevyřídil (#1522): „platil jsem hotově“ nebo „doplatek pošlu
 * v pondělí“. O penězích je podle příznaku `about_money`, který řekla Bára; text kód nečte (ADR 0041). Poznámka bez
 * příznaku (položená před #989) je o penězích, stejně jako když z ní vzniká paměť. Jediné místo tohoto pravidla.
 */
final class OpenMoneyNotes
{
    /** Čeká v místnosti zákazníka `$roomId` (i ve sloučených s ní) taková poznámka? Čte ve firmě z kontextu volajícího. */
    public static function waitIn(string $roomId): bool
    {
        return RoomSubject::openIn($roomId)->where('type', QuestionType::NAME)->where('payload->kind', CustomerNoteContent::NAME)
            ->where(fn (Builder $flag) => $flag->whereNull('payload->about_money')->orWhere('payload->about_money', true))
            ->exists();
    }
}
