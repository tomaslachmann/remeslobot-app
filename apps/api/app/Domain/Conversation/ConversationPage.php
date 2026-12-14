<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\Days\FoldedDay;
use App\Domain\Proposals\Proposal;

/**
 * Den rozhovoru, jak ho řemeslník otevře (den je stránka, vize 5.5): záznamy dne, nad nimi
 * poslední dřívější den s věcmi složený do jednoho řádku (`null`, když takový není) a u dneška
 * jedna věta o tom, co se změnilo (`null` u jiného dne). `replacements` jsou otázky, které ten
 * den nahradily jinou; nahrazení v rozhovoru záznam nezakládá, stopa se skládá z nich. `decided` jsou karty, které ten
 * den vyřídil on sám (#1811): z výpisu otevřených zmizely a aplikace z nich skládá stopu s jeho odpovědí.
 */
final readonly class ConversationPage
{
    /**
     * @param  array{id: string, first_day: string, return_date: string}|null  $absence  dnes trvající nepřítomnost čtenáře (#1607)
     * @param  list<Proposal>  $replacements
     * @param  list<Proposal>  $decided
     */
    public function __construct(
        public ConversationDay $day,
        public ?FoldedDay $previousDay,
        public ?ChangesSince $changes,
        public ?string $changeSentence,
        public array $replacements,
        public array $decided = [],
        public ?array $absence = null,
    ) {}
}
