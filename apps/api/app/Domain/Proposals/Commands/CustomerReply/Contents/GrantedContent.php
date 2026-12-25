<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents;

use App\Domain\Actions\Action;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;

/**
 * Obsah odpovědi, se kterým karta před odesláním zprávy provede i akce (dokument #2288). O nich rozhoduje dohoda
 * ({@see GrantedByAgreement}); příkaz ({@see CustomerReplyCommand}) je po souhlasu provede a zpráva odejde, jen když projdou.
 */
interface GrantedContent extends ReplyContent
{
    /**
     * @param  array<string, mixed>  $reply  ověřená odpověď
     * @return list<Action> prázdné = kartu smí schválit jen řemeslník
     */
    public function grantedActions(array $reply): array;

    /**
     * Odpověď, jak po souhlasu odejde (s vydaným odkazem do portálu, #2288); volá se, až akce prošly.
     *
     * @param  array<string, mixed>  $reply  ověřená odpověď
     * @return array<string, mixed>
     *
     * @throws Rejection zpráva neodejde
     */
    public function released(ApprovedCommand $command, array $reply): array;
}
