<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Types\WordedFromData;

/**
 * Karty, o kterých tah ví z toho, co dostal (#1717, živé ověření 18. 12. 2026 B1): karty, na které odkazuje okno
 * historie a vstupy tahu, karty čekající na řemeslníka a čerstvá oznámení ({@see WaitingProposals::cards()}) a karty,
 * které ty karty nahradily (Bára má jejich znění z `replaces`, {@see ReplacedCards}). Jedno pravidlo pro každou kartu,
 * podle druhu ani podle důvodu nahrazení se nevětví: co tah o kartě ví, má jako podklad i kontrola odpovědi, ne jen
 * v tahu, kdy výsledek karty přišel.
 *
 * Každá karta nese znění (`text`), fakta, ze kterých ho kód složil (`facts`: položky a součty dokladu ve tvaru
 * k vyslovení, {@see ProposalWording::facts()}; živé ověření 18. 12. 2026 B1': bez nich kontrola vracela pravdivý rozpad
 * staré karty, jejíž doklad už je přepsaný; karta bez faktů je nemá), stav (`state`: výsledek vyřízené karty, jinak stav karty), koho se týká (`customer`,
 * jako u výsledku karty v historii, když karta místnost zákazníka má) a kartu, která ji nahradila (`replaced_by`, podle
 * `supersedes_id` nástupce), takže platné a dřívější znění rozliší kontrola z dat, ne z textu. Oporou je jen znění,
 * které složil kód z dat ({@see ProposalWording::fromData()}, {@see WordedFromData}; review #2125 S1): kartu se zněním,
 * které napsala Bára sama (otázka větou, oznámení), kontrola nedostane; znění karty, na kterou řemeslník v tahu
 * odpověděl, má dál v `tradesman_said` (`in_reply_to`). Čte ve firmě z kontextu volajícího.
 */
final readonly class SeenCards
{
    public function __construct(private CardAnswers $answers, private ProposalWording $wording, private Proposals $proposals) {}

    /**
     * @param  list<ConversationEntry>  $entries  záznamy okna historie a vstupy tahu
     * @param  list<Proposal>  $shown  karty, které tah dostal mimo historii (čekající, oznámení)
     * @return list<array{card_id: string, text: string, facts?: array<string, mixed>, state: string, customer?: string, replaced_by?: string}> od nejstarší
     */
    public function of(array $entries, array $shown): array
    {
        $cards = $this->answers->referenced($entries);
        foreach ($shown as $card) {
            $cards[$card->id] ??= $card;
        }
        $cards += $this->load(array_diff(array_filter(array_map(fn (Proposal $card) => $card->supersedes_id, $cards)), array_keys($cards)));
        $successors = $cards === [] ? [] : Proposal::query()->whereIn('supersedes_id', array_keys($cards))->pluck('id', 'supersedes_id')->all();
        uasort($cards, fn (Proposal $a, Proposal $b) => [$a->created_at, $a->id] <=> [$b->created_at, $b->id]);

        $rooms = $this->proposals->customerRoomsOf(array_values($cards));
        $seen = [];
        foreach ($cards as $card) {
            $text = $this->wording->fromData($card);
            $customer = ($rooms[$card->id]['customer'] ?? null)?->shownName();
            if ($text !== null) {
                $successor = $successors[$card->id] ?? null;
                $facts = $this->wording->facts($card);
                $seen[] = [
                    'card_id' => $card->id,
                    'text' => $text,
                    ...($facts === [] ? [] : ['facts' => $facts]),
                    'state' => $card->outcome->value ?? $card->status->value,
                    ...($customer === null ? [] : ['customer' => $customer]),
                    ...(is_string($successor) ? ['replaced_by' => $successor] : []),
                ];
            }
        }

        return $seen;
    }

    /**
     * @param  array<array-key, string>  $ids
     * @return array<string, Proposal>
     */
    private function load(array $ids): array
    {
        $loaded = [];
        foreach ($ids === [] ? [] : Proposal::query()->whereKey(array_values($ids))->get() as $card) {
            $loaded[$card->id] = $card;
        }

        return $loaded;
    }
}
