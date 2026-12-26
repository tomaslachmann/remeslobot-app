<?php

namespace App\Domain\Papers\Rechecks\StillCurrent;

use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Papers\Sending\Outdated\OutdatedPaperNotices;
use App\Domain\Rooms\Outbound\Rechecks\ExplainsStop;
use App\Domain\Rooms\Outbound\Rechecks\RechecksEveryOrigin;
use App\Domain\Rooms\RoomMessage;

/**
 * Schválená zpráva s dokumentem ({@see AttachedPaper}) čeká na odeslání a dokument má mezitím novější verzi, nebo ho
 * někdo zahodil: neodejde (zakladatel 25. 12. 2026: „Neposlat a říct Vám to (Doporučeno)“). Pravidlo je totéž jako při
 * schválení ({@see ReleasePaper::refusal()}). Řemeslníkovi to řekne {@see OutdatedPaperNotices}.
 */
final readonly class PaperStillCurrentRecheck implements ExplainsStop, RechecksEveryOrigin
{
    public const string NAME = 'paper_not_current';

    public function name(): string
    {
        return self::NAME;
    }

    /** Stará verze neodejde ani se souhlasem řemeslníka; nová jde poslat novou zprávou. */
    public function askOnRetry(): bool
    {
        return false;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function whyNotSent(): string
    {
        return 'Neodešla, protože dokument, který s ní měl jít, se mezitím změnil nebo byl zahozen.';
    }

    public function stillValid(RoomMessage $message): bool
    {
        $attached = AttachedPaper::in(['claims' => $message->claims]);

        return $attached === null || ReleasePaper::refusal($attached->paperId, $attached->versionId) === null;
    }
}
