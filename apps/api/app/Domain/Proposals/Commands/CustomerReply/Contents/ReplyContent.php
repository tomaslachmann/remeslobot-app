<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Obsah odpovědi na kartě `customer_reply` (#227): co odpověď nese a co se s ním děje při ověření karty, při
 * schválení a po odeslání. Druh je v obsahu návrhu (`content`), takže ho kryje otisk; příkaz
 * ({@see CustomerReplyCommand}) obsah jen najde v registru a nevětví se. Druh neurčuje původ zprávy:
 * původ dál rozhoduje tah návrhu.
 */
interface ReplyContent extends Named
{
    /**
     * Ověří odpověď `$reply` při vzniku karty; `$replyTo` je vstup místnosti, na který odpovídá.
     *
     * @param  array<string, mixed>  $reply
     *
     * @throws Rejection
     */
    public function validate(array $reply, ?string $replyTo): void;

    /**
     * Proč schválená odpověď neodejde, protože to, o co se opírá, mezitím přestalo platit, nebo `null`.
     * Příkaz pak vrátí odmítnutí `claims_changed` s tímto důvodem.
     *
     * @param  array<string, mixed>  $reply
     */
    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string;

    /**
     * Klíč a platnost odchozí zprávy, se kterou schválená odpověď `$reply` odejde; volá se až po {@see refusal()} bez
     * důvodu. Zpráva ze šablony nese klíč a platnost jako při provedení (#227), ať ji přeověření před odesláním
     * (termín, který přestal platit, lhůta, kterou slibuje) zastaví stejně; jinak je to klíč příkazu bez platnosti.
     *
     * @param  array<string, mixed>  $reply
     * @return array{key: string, valid_until: CarbonImmutable|null}
     */
    public function delivery(ApprovedCommand $command, array $reply): array;

    /**
     * Co obsah zapíše po předání odpovědi odchozím zprávám s výsledkem `$sent` (i odmítnutým); volá se v transakci exekutora.
     *
     * @param  array<string, mixed>  $reply
     */
    public function sent(ApprovedCommand $command, array $reply, ?string $replyTo, Result $sent): void;
}
