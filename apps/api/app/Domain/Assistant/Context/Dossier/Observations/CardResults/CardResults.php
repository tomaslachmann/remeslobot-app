<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\CardResults;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Rejections\RejectionStreak;
use App\Domain\Proposals\Proposal;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „jak člověk vyřídil kartu“ (#1216, smyčka učení #1207 zdroj 1): výsledek karty, jak ho uložilo vyřízení
 * (`approved`, `declined`, `answered`…), podle příkazu a subjektu, napříč firmou. Jen ve složce firmy (rozhodnutí
 * orchestrátora 21. 11. 2026, review #1301 S2): místnost a zakázka mají tytéž karty i se zněním v `settled_cards`.
 * Jen karty, které vyřídil člověk ({@see SettledCards::decided()}, stejné pravidlo jako `settled_cards`). Příkaz je
 * druh návrhu ({@see RejectionStreak::kindOf()}, u schválení jméno odloženého příkazu), text se nečte. Řádek znění
 * nenese, říká jen, co se stalo; kartu pozná podle odkazu.
 *
 * TODO(#1207): výsledek „změněno“ chybí, schválení má jen souhlas a zamítnutí a karta se nedá před schválením upravit.
 */
final readonly class CardResults implements ObservationSource
{
    public const string NAME = 'card_results';

    public function __construct(private SettledCards $cards, private RejectionStreak $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        if (($focus['company_wide'] ?? false) !== true) {
            return [];
        }
        $shown = $this->cards->decided(SettledCards::ofCompany($since), $limit)->reverse();

        return array_values($shown->map(fn (Proposal $card): array => [
            'at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            'ref' => SettledCards::ref($card),
            'type' => $card->type,
            ...(($command = $this->kinds->kindOf($card)) === null ? [] : ['command' => $command]),
            'subject' => ['type' => $card->subject_type, 'id' => $card->subject_id],
            'result' => $card->outcome?->value,
        ])->all());
    }
}
