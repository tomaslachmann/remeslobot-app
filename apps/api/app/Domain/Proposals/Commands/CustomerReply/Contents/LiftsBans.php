<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents;

use App\Domain\Rules\RuleInEffect;

/** Obsah odpovědi, jehož karta umí pustit zprávu proti vlastní dohodě řemeslníka (ADR 0051: jednorázová výjimka). */
interface LiftsBans extends ReplyContent
{
    /**
     * Zákazy, které zprávu teď drží a karta je při vzniku neřekla: „ano“ k ní je nepustí. Prázdné i u karty, která žádný
     * zákaz nepouští.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @return list<RuleInEffect>
     */
    public function unseenBans(array $input, string $roomId, ?string $turnId): array;
}
