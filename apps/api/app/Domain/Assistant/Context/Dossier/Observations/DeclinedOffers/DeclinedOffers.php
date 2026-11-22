<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\DeclinedOffers;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Rejections\OfferRefusals as Declined;
use App\Domain\Proposals\Proposal;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „co jsem nabídla a odmítl jsi“ (#1215, smyčka učení #1207 zdroj 5): karta „Mám si to pamatovat?“, na kterou
 * řemeslník odpověděl „Ne“. Řádek nese větu, co se měla změnit (slova Báry), druh dohody a typy rozsahů, které byly na
 * výběr; kartu pozná podle odkazu. Sleduje se měsíc ({@see Declined::MONTHS}), ne jen období složky: tak dlouho se
 * odmítnutá nabídka neopakuje. U druhu s pevným cílem to hlídá i kód ({@see Declined::refusing()}), u volné dohody to
 * pozná jen model, který tyhle řádky vidí. Karty jen ve složce, kterou se týkají (firma všechny). Text se nečte.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class DeclinedOffers implements ObservationSource
{
    public const string NAME = 'declined_offers';

    public function __construct(private SettledCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $month = Declined::since();
        $cards = SettledCards::ofFocus($focus, $since->lt($month) ? $since : $month);
        if ($cards === null) {
            return [];
        }

        return array_values($this->cards->decided(Declined::only($cards), $limit)->reverse()->map(fn (Proposal $card): array => $this->row($card, $month, $timezone))->all());
    }

    /** @return Observation */
    private function row(Proposal $card, CarbonImmutable $month, Timezone $timezone): array
    {
        $scopes = is_array($card->payload['scopes'] ?? null) ? $card->payload['scopes'] : [];
        $change = $card->payload['change'] ?? null;

        /** @var Observation $row */
        $row = [
            'at' => IsoTimeRange::instantIn($card->settled_at ?? $month, $timezone),
            'ref' => SettledCards::ref($card),
            ...Dossier::shortened('change', is_string($change) ? $change : null),
            'rule_kind' => $card->payload['rule_kind'] ?? null,
            'scopes' => array_values(array_filter(array_map(fn (mixed $scope) => is_array($scope) ? $scope['scope_type'] ?? null : null, $scopes))),
            'result' => 'declined',
        ];

        return $row;
    }
}
