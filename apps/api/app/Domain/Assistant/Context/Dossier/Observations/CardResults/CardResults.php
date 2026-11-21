<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\CardResults;

use App\Domain\Assistant\Context\Dossier\Observations\FocusedCards;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Rejections\RejectionStreak;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Postřeh „jak řemeslník vyřídil kartu“ (#1216, smyčka učení #1207 zdroj 1): výsledek karty, jak ho uložilo vyřízení
 * (`approved`, `declined`, `answered`…), podle příkazu a subjektu. Jen karty, které vyřídil člověk
 * ({@see CardConversation::decider()}, stejné pravidlo jako `settled_cards`): co stáhla Bára nebo kód, řemeslník
 * nerozhodl. Příkaz je druh návrhu ({@see RejectionStreak::kindOf()}, u schválení jméno odloženého příkazu), text se
 * nečte. Řádek nenese znění: říká, co se stalo, znění karty je v `settled_cards` a na adrese karty.
 *
 * „Změněno“ zatím nevznikne: schválení má jen souhlas a zamítnutí, schválená karta se provede beze změny.
 */
final readonly class CardResults implements ObservationSource
{
    public const string NAME = 'card_results';

    public function __construct(private CardConversation $cards, private RejectionStreak $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        /** @var Collection<int, Proposal> $settled */
        $settled = FocusedCards::settled($focus, $since)?->get()->toBase() ?? collect();
        $shown = $settled->filter(fn (Proposal $card) => $this->cards->decider($card) !== null)->take($limit)->reverse();

        return array_values($shown->map(fn (Proposal $card): array => [
            'at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            'address' => FocusedCards::address($card),
            'type' => $card->type,
            ...(($command = $this->kinds->kindOf($card)) === null ? [] : ['command' => $command]),
            'subject' => ['type' => $card->subject_type, 'id' => $card->subject_id],
            'result' => $card->outcome?->value,
        ])->all());
    }
}
