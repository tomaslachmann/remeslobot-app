<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Result;
use Carbon\CarbonImmutable;

/**
 * Port: tvrzení schválené odpovědi zákazníkovi ověřená znovu při schválení (#630). Řemeslník
 * schválil text s hodnotami z tvrzení (cena z ceníku); než odejde, musí každé tvrzení mít pořád
 * oporu v aktuálním scénáři a text z aktuálních hodnot musí být přesně ten, který na kartě viděl.
 * Implementuje ho modul Assistant (tvrzení a scénář jsou jeho), ať Proposals nezávisí na tazích.
 */
interface ApprovedClaims
{
    /**
     * Proč odpověď `$reply` (`text`, `draft` se zástupnými místy, `claims`) neodejde, nebo `null`.
     * Scénář je pro zákazníka místnosti `$roomId` a kanál zprávy `$inputId`, na kterou odpovídá;
     * zmizelou zprávu odmítnou odchozí zprávy (`input_gone`), port ji neposuzuje.
     *
     * @param  array<string, mixed>  $reply
     */
    public function refusal(string $companyId, string $roomId, string $inputId, array $reply): ?string;

    /**
     * Schválená odpověď přijatá odchozími zprávami (`$sent`) nese čas pro zákazníka: zapíše se pod
     * `$idempotencyKey`, jako by odešel přímo z tahu (#714). `$offeredAt` je vznik návrhu: tehdy čas
     * prošel lhůtou, ne až při schválení. Volá se v transakci exekutora.
     *
     * @param  array<string, mixed>  $reply
     */
    public function recordApprovedOffers(string $companyId, string $roomId, string $inputId, array $reply, Result $sent, string $idempotencyKey, CarbonImmutable $offeredAt): void;
}
