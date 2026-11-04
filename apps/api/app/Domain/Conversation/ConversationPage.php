<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\Days\FoldedDay;

/**
 * Den rozhovoru, jak ho řemeslník otevře (den je stránka, vize 5.5): záznamy dne, nad nimi
 * poslední dřívější den s věcmi složený do jednoho řádku (`null`, když takový není) a u dneška
 * jedna věta o tom, co se změnilo (`null` u jiného dne).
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
