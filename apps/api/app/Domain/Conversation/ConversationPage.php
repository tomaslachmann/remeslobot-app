<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\Days\FoldedDay;

/**
 * Den rozhovoru, jak ho řemeslník otevře (den je stránka, vize 5.5): záznamy dne, nad nimi
 * předchozí den složený do jednoho řádku (`null`, když v něm žádná věc nebyla) a u dneška jedna
 * věta o tom, co se změnilo od Minule (`null` u jiného dne a dokud řemeslník rozhovor neviděl).
 */
final readonly class ConversationPage
{
    public function __construct(
        public ConversationDay $day,
        public ?FoldedDay $previousDay,
        public ?ChangesSince $changes,
        public ?string $changeSentence,
    ) {}
}
